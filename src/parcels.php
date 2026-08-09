<?php

declare(strict_types=1);

/**
 * Největší výřez, pro který se ještě posílají parcely, ve čtverečních stupních.
 *
 * Nad touto plochou se vrátí prázdný seznam s příznakem `zoom_in` a mapa
 * uživatele vyzve, ať přiblíží. Hodnota je doladěná měřením celého řetězce
 * v prohlížeči (stažení + JSON.parse + vykreslení), ne odhadnutá:
 *
 *   plocha    šířka     parcel   odpověď   celkem
 *   2,0e-4    1,3 km     1 331   0,55 MB     46 ms
 *   1,0e-3    2,9 km     5 669   2,36 MB    209 ms   <- zvolený limit
 *   2,0e-3    4,1 km    11 121   4,58 MB    350 ms
 *   1,35e-2  10,7 km    17 256   6,75 MB    559 ms   (celý rozsah dat)
 *
 * Zvoleno 1,0e-3, protože pauza kolem 200 ms po dotažení pohybu ještě splyne
 * s pohybem samotným, kdežto půl sekundy už je vidět. Měřeno na rychlém stroji,
 * takže je v hodnotě schválně rezerva — na pomalejším počítači recenzenta
 * poroste celý řetězec úměrně.
 *
 * Limit se nestal zbytečným ani po nasazení canvas rendereru na klientovi:
 * drží aplikaci plynulou i kdyby přibyla další katastrální území, kde by počet
 * parcel rostl, aniž by se cokoliv jiného změnilo.
 */
const MAX_BBOX_AREA = 0.001;

/**
 * Vrátí parcely v zadaném výřezu jako GeoJSON FeatureCollection.
 *
 * Odpověď se skládá spojováním řetězců, ne přes json_encode() celého pole:
 * geometrie je v databázi už uložená jako hotový GeoJSON, takže by ji
 * json_encode() musel nejdřív rozebrat a znovu složit. Takto je sestavení
 * 17 000 prvků otázkou jednotek milisekund.
 *
 * Vlastnosti (`properties`) zůstávají prázdné záměrně — mapa potřebuje jen
 * tvar a identifikátor, popisky se dotahují až kliknutím přes parcelDetail().
 */
function parcelsInBbox(PDO $pdo, float $west, float $south, float $east, float $north): string
{
    if (($east - $west) * ($north - $south) > MAX_BBOX_AREA) {
        return '{"type":"FeatureCollection","zoom_in":true,"features":[]}';
    }

    $statement = $pdo->prepare('
        SELECT ref, geometry
        FROM parcels
        WHERE min_lon < :east AND max_lon > :west
          AND min_lat < :north AND max_lat > :south
    ');

    $statement->execute([
        'west' => $west, 'south' => $south, 'east' => $east, 'north' => $north,
    ]);

    $features = [];

    foreach ($statement as $row) {
        $features[] = '{"type":"Feature","id":' . json_encode($row['ref'])
            . ',"geometry":' . $row['geometry'] . ',"properties":{}}';
    }

    return '{"type":"FeatureCollection","zoom_in":false,"features":['
        . implode(',', $features) . ']}';
}

/**
 * Nejmíň znaků, které musí dotaz na vyhledávání mít.
 *
 * Bez limitu by jeden nebo dva znaky přes LIKE '%…%' sedly na stovky parcel
 * najednou. Kontroluje se v public/api/index.php, konstanta je tady, protože
 * patří logicky k SEARCH_RESULT_LIMIT a searchParcels() níž.
 */
const SEARCH_MIN_QUERY_LENGTH = 2;

/**
 * Kolik shod vyhledávání vrátí nejvýš najednou.
 *
 * Parcelní číslo samo o sobě není napříč katastrálními územími jedinečné
 * (ověřeno dřív, viz komentář u nationalCadastralReference v README) — i
 * krátký dotaz tak může sednout na desítky řádků napříč různými k.ú.
 */
const SEARCH_RESULT_LIMIT = 25;

/**
 * Najde parcely, jejichž parcelní číslo obsahuje $query, řazené podle
 * katastrálního území a čísla.
 *
 * Vrací i název k.ú. — samotné parcelní číslo v seznamu shod nestačí
 * k rozlišení (viz komentář u SEARCH_RESULT_LIMIT). Natahuje o jeden řádek
 * víc, než je limit, aby volající (public/api/index.php) poznal, že shod
 * je víc, a mohl na to upozornit, místo aby seznam tiše useknul.
 *
 * Vrací i obalový obdélník (min/max lon/lat) — klient na něj po výběru
 * ze seznamu přesune mapu (fitBounds), protože vybraná parcela nemusí být
 * v aktuálně vykresleném výřezu vůbec vidět.
 *
 * Znaky '%' a '_' se v $query escapují — bez toho by je LIKE bral jako
 * zástupné znaky a chování by nesedělo s tím, co uživatel vidí, že napsal.
 */
function searchParcels(PDO $pdo, string $query): array
{
    $statement = $pdo->prepare("
        SELECT p.ref, p.parcel_number, z.name AS zoning_name,
               p.min_lon, p.min_lat, p.max_lon, p.max_lat
        FROM parcels p
        JOIN zonings z ON z.code = p.zoning_code
        WHERE p.parcel_number LIKE :query ESCAPE '\\'
        ORDER BY z.name, p.parcel_number
        LIMIT :limit
    ");

    $statement->bindValue('query', '%' . addcslashes($query, '%_\\') . '%', PDO::PARAM_STR);
    $statement->bindValue('limit', SEARCH_RESULT_LIMIT + 1, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

/**
 * Vrátí údaje o jedné parcele pro informační panel, nebo null když neexistuje.
 *
 * Číselníky se připojují LEFT JOINem — druh pozemku i způsob využití mohou
 * v datech chybět (ČÚZK je u části parcel nevede) a taková parcela musí přesto
 * jít zobrazit. Vlastník mezi údaji není: ve svobodných datech ČÚZK není
 * dostupný, viz vědomé rozhodnutí v docs/plan.md.
 */
function parcelDetail(PDO $pdo, string $ref): ?array
{
    $statement = $pdo->prepare('
        SELECT p.ref,
               p.parcel_number,
               p.area_m2,
               z.name       AS zoning_name,
               land_type.label AS land_type_label,
               land_use.label  AS land_use_label,
               land_type.definition AS land_type_definition
        FROM parcels p
        JOIN zonings z ON z.code = p.zoning_code
        LEFT JOIN codelist_values land_type
               ON land_type.codelist = \'LandType\' AND land_type.code = p.land_type
        LEFT JOIN codelist_values land_use
               ON land_use.codelist = \'LandUse\'  AND land_use.code = p.land_use
        WHERE p.ref = :ref
    ');

    $statement->execute(['ref' => $ref]);

    return $statement->fetch() ?: null;
}
