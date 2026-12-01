<?php
require __DIR__ . '/harness.php'; // Pokretanje: php tests/test-core.php

$fails = 0;
function ok( $cond, $msg ) { global $fails; echo ( $cond ? "  PASS " : "  FAIL " ) . $msg . "\n"; if ( ! $cond ) { $fails++; } }

echo "== Format\n";
ok( SCJ_Format::parse_price( '1.234,56' ) === 1234.56, 'parse 1.234,56' );
ok( SCJ_Format::parse_price( '12,5 €' ) === 12.5, 'parse 12,5 €' );
ok( SCJ_Format::parse_price( '1,234.50' ) === 1234.5, 'parse 1,234.50' );
ok( SCJ_Format::parse_price( '' ) === null && SCJ_Format::parse_price( 'abc' ) === null, 'parse prazno/abc = null' );
ok( SCJ_Format::date_hr( '2026-09-10' ) === '10. 9. 2026.', 'datum 10. 9. 2026.' );
ok( SCJ_Format::money( 45 ) === '45,00 €', 'money 45,00 €' );
ok( 'Ulica Ivana Gundulića 5 Čakovec' === SCJ_Format::name_part( 'Ulica Ivana Gundulića 5, Čakovec' ) && 'Vukovarska 20-2 Osijek' === SCJ_Format::name_part( 'Vukovarska 20/2  Osijek' ), 'dio naziva datoteke: kako je upisan, bez zareza i kose crte' );
$pl = array();
foreach ( array( 1, 2, 5, 11, 12, 14, 21, 22, 25, 101, 111 ) as $n ) {
	$pl[] = $n . ' ' . SCJ_Format::plural( $n, 'stavka', 'stavke', 'stavki' );
}
ok( '1 stavka,2 stavke,5 stavki,11 stavki,12 stavki,14 stavki,21 stavka,22 stavke,25 stavki,101 stavka,111 stavki' === implode( ',', $pl ), 'hrvatska množina' );

echo "== Postavke\n";
SCJ_Settings::ensure_defaults();
ok( count( SCJ_Settings::missing() ) === 4, 'bez WooCommercea nedostaju OIB ili matični broj, oblik, adresa i oznaka' );
SCJ_Settings::update( array( 'oblik_objekta' => 'Internet trgovina', 'adresa' => 'Ilica 1, Zagreb', 'oznaka' => 'WEB1', 'oib' => '12345678901' ) );
ok( ! SCJ_Settings::missing(), 'postavke potpune' );
$san = SCJ_Settings::sanitize( array( 'zadrzi_dana' => '5', 'formati' => array( 'pdf' ), 'vrijeme_objave' => '25:00', 'decimalni_separator' => ';' ) );
ok( 16 === $san['zadrzi_dana'] && array( 'csv' ) === $san['formati'] && '01:00' === $san['vrijeme_objave'] && ',' === $san['decimalni_separator'], 'sanitize: min 16 dana, neispravni format/vrijeme odbijeni' );

echo "== Stavke\n";
$u1 = t_add_post( 'Šišanje, muško', array( 'tip' => 'usluga', 'cijena' => '15', 'sidrena' => '14' ), 'publish', 1 );
$u2 = t_add_post( 'Bojanje "kratka kosa"; s pranjem', array( 'tip' => 'usluga', 'cijena' => '40', 'akcijska' => '32', 'akcija_naziv' => 'Jesenska akcija', 'sidrena' => '40' ), 'publish', 2 );
$u3 = t_add_post( 'Usluga bez sidrene', array( 'tip' => 'usluga', 'cijena' => '10' ), 'publish', 3 );
$u4 = t_add_post( 'Samo B2B', array( 'tip' => 'usluga', 'cijena' => '99', 'sidrena' => '99', 'iskljuci' => '1' ) );
$u5 = t_add_post( 'Skica', array( 'tip' => 'usluga', 'cijena' => '5' ), 'draft' );
$p1 = t_add_post( 'Šampon 500 ml', array( 'tip' => 'proizvod', 'cijena' => '8', 'sidrena' => '7.5', 'datum' => '2025-05-02', 'jedinica' => 'l', 'kolicina' => '0.5', 'barkod' => '3850000000001', 'marka' => 'Kozmo', 'sifra' => 'SAM-500', 'dostupno' => '0' ) );
$d = SCJ_Items::data( $u2 );
ok( $d['na_akciji'] && 32.0 === $d['trenutna'] && 40.0 === $d['redovna'], 'akcijska cijena prepoznata' );
ok( '2026-09-10' === SCJ_Items::data( $u1 )['datum'], 'zadani datum 10. 9. 2026.' );
ok( '2025-05-02' === SCJ_Items::data( $p1 )['datum'], 'vlastiti datum 2. 5. 2025.' );
ok( count( SCJ_Items::ids( 'usluga' ) ) === 4 && count( SCJ_Items::ids() ) === 5, 'filtriranje po vrsti i statusu' );

echo "== Povijest i najniža cijena u 30 dana\n";
global $wpdb;
$ins = function ( $item, $reg, $price, $days_ago ) use ( $wpdb ) {
	$wpdb->insert( 'wp_scj_price_log', array( 'item' => $item, 'regular' => $reg, 'price' => $price, 'logged_at' => gmdate( 'Y-m-d H:i:s', time() - $days_ago * 86400 ) ), array() );
};
$ins( 'st:X', 50, 50, 60 );   // 50 od prije 60 dana
$ins( 'st:X', 50, 45, 20 );   // kratka akcija 45 prije 20 dana
$ins( 'st:X', 50, 50, 15 );   // natrag na 50
$ins( 'st:X', 50, 40, 2 );    // nova akcija 40 prije 2 dana
ok( 45.0 === SCJ_History::omnibus_lowest( 'st:X', 40 ), 'najniža prije sniženja = 45 (akcija unutar 30 dana)' );
$ins( 'st:Y', 50, 30, 50 );
$ins( 'st:Y', 50, 50, 40 );
$ins( 'st:Y', 50, 42, 1 );
ok( 50.0 === SCJ_History::omnibus_lowest( 'st:Y', 42 ), 'akcija starija od 30 dana se ne računa (=50)' );
ok( null === SCJ_History::omnibus_lowest( 'st:NEMA', 10 ), 'bez povijesti = null' );
ok( true === SCJ_History::record( 'st:Z', 10, 10 ) && false === SCJ_History::record( 'st:Z', 10, 10 ) && true === SCJ_History::record( 'st:Z', 10, 9 ), 'bilježi samo promjene' );
$ins( 'st:OLD', 1, 1, 500 );
$ins( 'st:OLD', 1, 2, 450 );
$ins( 'st:OLD', 1, 3, 10 );
$ins( 'st:ONLYOLD', 1, 5, 500 );
SCJ_History::purge();
ok( 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_scj_price_log WHERE item='st:OLD'" ) && 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_scj_price_log WHERE item='st:ONLYOLD'" ), 'purge briše staro, čuva zadnji zapis' );

echo "== Objava\n";
ok( SCJ_Exporter::publish( 'test' ) === true, 'publish vraća true' );
$files = SCJ_Exporter::files();
$names = array_column( $files, 'name' );
print_r( $names );
ok( count( $files ) === 4, '4 datoteke (proizvodi/usluge × csv/xml)' );
$re = '/^12345678901_Internet trgovina_Ilica 1 Zagreb_WEB1_(?:roba|usluge)_(\d+)_\d{8}_\d{4}\.csv$/';
$np = preg_match( $re, SCJ_Exporter::latest( 'proizvodi', 'csv' )['name'], $mp );
$nu = preg_match( $re, SCJ_Exporter::latest( 'usluge', 'csv' )['name'], $mu );
ok( $np && $nu, 'nazivi prema pravilniku: OIB_oblik_adresa_oznaka_vrsta_broj_GGGGMMDD_SSMM' );
ok( $np && $nu && array( 1, 2 ) === array( min( (int) $mp[1], (int) $mu[1] ), max( (int) $mp[1], (int) $mu[1] ) ) && 2 === (int) get_option( 'scj_counter' ), 'proizvodi i usluge: zasebni brojevi pohrane (1 i 2), brojač na 2' );
$csv = file_get_contents( $GLOBALS['T_UP'] . '/cjenici/' . SCJ_Exporter::latest( 'usluge', 'csv' )['name'] );
echo $csv;
$lines = array_map( function ( $l ) { return str_getcsv( $l, ';', '"', '' ); }, array_filter( explode( "\n", $csv ) ) );
ok( $lines[0] === array( 'naziv', 'maloprodajna_cijena', 'posebni_oblik_prodaje', 'bazna_cijena' ), 'zaglavlje usluga' );
ok( count( $lines ) === 4, '3 usluge (isključena i skica nisu u cjeniku)' );
ok( $lines[2] === array( 'Bojanje "kratka kosa"; s pranjem', '32,00', 'da', '40,00' ), 'akcija, navodnici i ; ispravno' );
ok( $lines[3][3] === '', 'nedostajuća sidrena ostaje prazna' );
$t0 = new DateTimeImmutable( '2026-11-17 07:45:00', wp_timezone() );
ok( '12345678901_Internet trgovina_Ilica 1 Zagreb_WEB1_roba_104_20261117_0745.csv' === SCJ_Exporter::file_name( 'proizvodi', 104, $t0, 'csv' ), 'naziv datoteke: primjer s fiksnim vremenom' );
SCJ_Settings::update( array( 'sva_mjesta' => 1, 'maticni_broj' => '98765432' ) );
ok( '98765432_ZA_SVA_PRODAJNA_MJESTA_usluge_7_20261117_0745.xml' === SCJ_Exporter::file_name( 'usluge', 7, $t0, 'xml' ) && array() === SCJ_Settings::missing(), 'isti cjenik za sva mjesta + matični broj umjesto OIB-a' );
SCJ_Settings::update( array( 'sva_mjesta' => 0, 'maticni_broj' => '' ) );
$pcsv = file_get_contents( $GLOBALS['T_UP'] . '/cjenici/' . SCJ_Exporter::latest( 'proizvodi', 'csv' )['name'] );
echo $pcsv;
$pl = str_getcsv( explode( "\n", $pcsv )[1], ';', '"', '' );
ok( $pl === array( 'Šampon 500 ml', 'SAM-500', 'Kozmo', '0,50', 'l', '8,00', 'ne', '16,00', '', '3850000000001', '7,50' ), 'redak proizvoda: propisani redoslijed, EAN u svom stupcu' );

$xmlf = $GLOBALS['T_UP'] . '/cjenici/' . SCJ_Exporter::latest( 'usluge', 'xml' )['name'];
libxml_use_internal_errors( true );
$x = simplexml_load_file( $xmlf );
ok( false !== $x, 'XML je ispravno formiran' );
ok( $x && 3 === count( $x->usluge->usluga ) && '32.00' === (string) $x->usluge->usluga[1]->maloprodajna_cijena && 'WEB1' === (string) $x->trgovac->oznaka_prodajnog_objekta, 'XML sadržaj (točka kao decimala)' );
echo file_get_contents( $xmlf );

$log = get_option( 'scj_log' );
$l   = end( $log );
ok( 1 === $l['missing'] && 3 === $l['counts']['usluge'] && 1 === $l['counts']['proizvodi'], 'dnevnik: 1 bez sidrene, brojevi' );
ok( SCJ_Scheduler::published_today(), 'published_today()' );
$json = json_decode( file_get_contents( $GLOBALS['T_UP'] . '/cjenici/index.json' ), true );
ok( 4 === count( $json['cjenici'] ), 'index.json navodi 4 datoteke' );
ok( file_exists( $GLOBALS['T_UP'] . '/cjenici/index.html' ), 'index.html postoji' );
ok( ! glob( $GLOBALS['T_UP'] . '/cjenici/*.tmp' ), 'nema zaostalih .tmp' );

echo "== Druga objava ne prepisuje, arhiva i čišćenje\n";
sleep( 1 );
SCJ_Exporter::publish( 'test 2' );
ok( 8 === count( SCJ_Exporter::files() ), 'druga objava = nove datoteke (8 ukupno)' );
ok( 4 === (int) get_option( 'scj_counter' ) && false === strpos( SCJ_Exporter::latest( 'usluge', 'csv' )['name'], '_WEB1_1_' ) && false === strpos( SCJ_Exporter::latest( 'usluge', 'csv' )['name'], '_WEB1_2_' ), 'broj pohrane raste (druga objava: 3 i 4)' );
$old = $GLOBALS['T_UP'] . '/cjenici/Internet-trgovina_Ilica-1-Zagreb_WEB1_00000_20260801-060000_usluge.csv';
file_put_contents( $old, "x" );
touch( $old, time() - 40 * 86400 );
$recent = $GLOBALS['T_UP'] . '/cjenici/Internet-trgovina_Ilica-1-Zagreb_WEB1_00000_20260901-060000_usluge.xml';
file_put_contents( $recent, "x" );
touch( $recent, time() - 25 * 86400 );
SCJ_Exporter::cleanup();
ok( ! file_exists( $old ) && file_exists( $recent ), 'briše >35 dana, čuva <30 dana' );

echo "== Važeći cjenik = zadnja objava\n";
ok( SCJ_Exporter::current( 'usluge', 'csv' )['name'] === SCJ_Exporter::latest( 'usluge', 'csv' )['name'], 'current = latest dok se vrsta objavljuje' );
update_post_meta( $p1, '_scj_iskljuci', '1' ); // Jedini proizvod izvan cjenika: objavljuju se samo usluge.
sleep( 1 );
SCJ_Exporter::publish( 'test 3' );
ok( null === SCJ_Exporter::current( 'proizvodi', 'csv' ) && null !== SCJ_Exporter::latest( 'proizvodi', 'csv' ), 'vrsta koja se više ne objavljuje: samo u arhivi, nije važeća' );
ok( false === strpos( SCJ_Frontend::sc_arhiva(), 'Proizvodi' ) && false !== strpos( SCJ_Frontend::sc_arhiva(), 'Usluge – CSV' ), '[sidrena_arhiva] navodi samo važeće datoteke' );
update_post_meta( $p1, '_scj_iskljuci', '' );

echo "== Uživo (REST)\n";
$live = SCJ_Exporter::build_live( 'usluge', 'csv' );
ok( 4 === count( array_filter( explode( "\n", $live ) ) ), 'build_live usluge csv' );

echo "== Raspored\n";
SCJ_Settings::update( array( 'vrijeme_objave' => '06:00' ) );
$ts = SCJ_Scheduler::next_publish_ts();
ok( '06:00' === wp_date( 'H:i', $ts ) && $ts > time() && $ts - time() <= 86400, 'sljedeća objava u 06:00 po zagrebačkom vremenu' );

echo "== Bez dvostruke dnevne objave\n";
SCJ_Settings::update( array( 'vrijeme_objave' => '00:00' ) );
delete_transient( 'scj_lock' );
update_option( 'scj_last_success', time() ); // Kontrolna objava (scj_tick) upravo je objavila.
$n_before = count( SCJ_Exporter::files() );
SCJ_Scheduler::run_daily();
ok( count( SCJ_Exporter::files() ) === $n_before && wp_next_scheduled( 'scj_daily' ) > time(), 'dnevna objava preskočena nakon kontrolne, sljedeća zakazana' );
update_option( 'scj_last_success', SCJ_Scheduler::today_target()->getTimestamp() - 60 ); // Zadnja objava prije današnjeg vremena objave.
SCJ_Scheduler::run_daily();
ok( count( SCJ_Exporter::files() ) > $n_before, 'dnevna objava radi kad nakon vremena objave još nije objavljeno' );
SCJ_Settings::update( array( 'vrijeme_objave' => '06:00' ) );

echo "== Akcije s datumom (stavke)\n";
$jucer = wp_date( 'Y-m-d', time() - 86400 );
$sutra = wp_date( 'Y-m-d', time() + 86400 );
$danas = wp_date( 'Y-m-d' );
$a1 = t_add_post( 'Akcija buduća', array( 'tip' => 'usluga', 'cijena' => '50', 'akcijska' => '40', 'akcija_od' => $sutra, 'sidrena' => '50' ), 'draft' );
$a2 = t_add_post( 'Akcija traje', array( 'tip' => 'usluga', 'cijena' => '50', 'akcijska' => '40', 'akcija_od' => $jucer, 'akcija_do' => $danas, 'sidrena' => '50' ), 'draft' );
$a3 = t_add_post( 'Akcija istekla', array( 'tip' => 'usluga', 'cijena' => '50', 'akcijska' => '40', 'akcija_do' => $jucer, 'sidrena' => '50' ), 'draft' );
$d1 = SCJ_Items::data( $a1 ); $d2 = SCJ_Items::data( $a2 ); $d3 = SCJ_Items::data( $a3 );
ok( ! $d1['na_akciji'] && 50.0 === $d1['trenutna'], 'akcija od sutra još ne vrijedi' );
ok( $d2['na_akciji'] && 40.0 === $d2['trenutna'], 'akcija od jučer do danas (uključivo) vrijedi' );
ok( ! $d3['na_akciji'] && 50.0 === $d3['trenutna'], 'akcija do jučer je istekla' );
ok( SCJ_Items::sale_from_ts( $d2 ) === ( new DateTimeImmutable( $jucer . ' 00:00:00', wp_timezone() ) )->getTimestamp() && null === SCJ_Items::sale_from_ts( $d3 ), 'početak akcije za najnižu cijenu = ponoć po zagrebačkom vremenu' );

echo "== Kratki kod\n";
$html = SCJ_Frontend::sc_cjenik( array( 'vrsta' => 'usluge' ) );
ok( false !== strpos( $html, 'Cijena na dan 10. 9. 2026.' ) && false !== strpos( $html, '<del>40,00 €</del>' ), 'tablica s naslovom sidrene cijene i precrtanom cijenom' );
ok( false !== strpos( $html, 'Najniža cijena u zadnjih 30 dana prije sniženja: 40,00 €' ), 'najniža cijena kod akcije (bez povijesti = redovna)' );
echo $html, "\n";
$sid = SCJ_Frontend::sc_cijena( array( 'id' => $u1, 'prikaz' => 'sidrena' ) );
ok( '<span class="scj-sidrena">Cijena na dan 10. 9. 2026.: 14,00 €</span>' === $sid, 'prikaz="sidrena" ispisuje samo sidrenu cijenu' );
ok( '<span class="scj-sidrena">14,00 €</span>' === SCJ_Frontend::sc_cijena( array( 'id' => $u1, 'prikaz' => 'sidrena', 'oznaka' => '' ) ), 'oznaka="" = samo iznos' );
ok( false !== strpos( SCJ_Frontend::sc_cijena( array( 'id' => $u1, 'prikaz' => 'sidrena', 'oznaka' => 'Na dan {datum}' ) ), 'Na dan 10. 9. 2026. 14,00 €' ), 'vlastita oznaka s {datum}' );
ok( '' === SCJ_Frontend::sc_cijena( array( 'id' => $u3, 'prikaz' => 'sidrena' ) ) && '' === SCJ_Frontend::sc_cijena( array( 'id' => $u1, 'prikaz' => 'najniza' ) ), 'bez sidrene / bez akcije = prazno' );
ok( false !== strpos( SCJ_Frontend::sc_cijena( array( 'id' => $u2, 'prikaz' => 'najniza' ) ), '40,00 €' ) && false === strpos( SCJ_Frontend::sc_cijena( array( 'id' => $u2, 'prikaz' => 'cijena' ) ), 'scj-sidrena' ), 'prikaz="najniza" i prikaz="cijena"' );
ok( false !== strpos( SCJ_Frontend::sc_cijena( array( 'sifra' => 'SAM-500', 'prikaz' => 'sidrena' ) ), '7,50 €' ) && '' === SCJ_Frontend::sc_cijena( array( 'sifra' => 'NEMA' ) ), 'odabir stavke po šifri' );
$st = scj_stavka( 'SAM-500' );
ok( $st && '7,50 €' === $st['sidrena_tekst'] && 'Cijena na dan 2. 5. 2025.:' === $st['oznaka_sidrene'] && null === scj_stavka( 99999 ), 'scj_stavka() za predloške' );

echo "== Cijene iz tuđih polja\n";
ok( 45.0 === SCJ_Format::parse_price( '45 €' ) && 45.0 === SCJ_Format::parse_price( '45,00 EUR' ) && 45.0 === SCJ_Format::parse_price( 'od 45' ) && 45.0 === SCJ_Format::parse_price( '45,-' ), 'parse "45 €", "45,00 EUR", "od 45", "45,-"' );
ok( 1234.5 === SCJ_Format::parse_price( '1 234,50 €' ) && 12.9 === SCJ_Format::parse_price( 'Od 12,90 eur' ) && null === SCJ_Format::parse_price( 'na upit' ), 'parse razmak u tisućicama, "Od ... eur", "na upit" = null' );

echo "== Vlastiti tipovi zapisa (izvori)\n";
SCJ_Sources::init();
$izv = SCJ_Sources::sanitize(
	array(
		// Egeria: Phox Studio, tip "proizvod", cijena s PDV-om, bazna u polju bazna_cijena, prijevodi s _pt_source.
		array( 'post_type' => 'proizvod', 'tip' => 'proizvod', 'cijena' => 'cijena', 'sifra' => 'ref_broj', 'marka' => 'brend|=Egeria', 'jedinica' => '=kom', 'sidrena' => 'bazna_cijena', 'preskoci' => '_pt_source', 'barkod' => '=123', 'sidrena_ista' => 'bazna_ista' ),
		array( 'post_type' => 'usluga', 'tip' => 'usluga', 'cijena' => 'cijena_usluge', 'akcijska' => 'akcija', 'jedinica' => '=sat' ),
		array( 'post_type' => 'usluga', 'tip' => 'proizvod', 'cijena' => 'x' ),        // duplikat: odbačen
		array( 'post_type' => 'product', 'cijena' => '_price' ),                       // WooCommerce: nije dopušten
		array( 'post_type' => 'nepostoji', 'cijena' => 'cijena' ),
		array( 'post_type' => 'clanak', 'tip' => 'usluga', 'cijena' => '' ),           // bez polja cijene
		array( 'post_type' => '' ),
	)
);
ok( 2 === count( $izv ) && 'proizvod' === $izv[0]['post_type'] && 'usluga' === $izv[1]['post_type'], 'sanitize: duplikat, Woo, nepostojeći tip i red bez cijene odbačeni' );
ok( 'brend|=Egeria' === $izv[0]['marka'] && '=kom' === $izv[0]['jedinica'] && '' === $izv[0]['barkod'] && '_pt_source' === $izv[0]['preskoci'] && ! isset( $izv[0]['sidrena_ista'] ), 'sanitize: stalna vrijednost samo za jedinicu i marku, nema više "ista kao cijena"' );
SCJ_Settings::update( array( 'izvori' => $izv ) );

$e1 = t_add_cpt( 'proizvod', 'Krema za ruke 75 ml', array( 'cijena' => '8.9', 'bazna_cijena' => '8.9', 'ref_broj' => 'EG-101' ) );
$e2 = t_add_cpt( 'proizvod', 'Sapun lavanda', array( 'cijena' => '4,50', 'bazna_cijena' => '4.2', 'brend' => 'Lavanda d.o.o.' ) );
$e3 = t_add_cpt( 'proizvod', 'Ulje bez cijene', array( 'bazna_cijena' => '' ) );
$e4 = t_add_cpt( 'proizvod', 'Balzam bez bazne', array( 'cijena' => '12', 'bazna_cijena' => '' ) );
$e5 = t_add_cpt( 'proizvod', 'Skica proizvoda', array( 'cijena' => '3' ), 'draft' );
$e6 = t_add_cpt( 'proizvod', 'Samo za salone', array( 'cijena' => '30', 'bazna_cijena' => '30', '_scj_iskljuci' => '1' ) );
$e7 = t_add_cpt( 'proizvod', 'Tonik', array( 'cijena' => '9', 'bazna_cijena' => '7' ) );
$t1 = t_add_cpt( 'proizvod', 'Hand cream 75 ml', array( 'cijena' => '8.9', 'bazna_cijena' => '8.9', 'ref_broj' => 'EG-101', '_pt_source' => (string) $e1 ) );
$d1 = SCJ_Sources::data( $e1 );
ok( 8.9 === $d1['redovna'] && 8.9 === $d1['sidrena'] && false !== strpos( $d1['sidrena_opis'], 'bazna_cijena' ), 'bazna iz polja bazna_cijena' );
ok( 'cpt:' . $e1 === $d1['item'] && 'EG-101' === $d1['sifra'] && 'Egeria' === $d1['marka'] && 'kom' === $d1['jedinica'] && 'proizvod' === $d1['tip'], 'šifra iz ref_broj, zadana marka Egeria, jedinica =kom' );
$d2 = SCJ_Sources::data( $e2 );
ok( 4.5 === $d2['redovna'] && 4.2 === $d2['sidrena'] && 'Lavanda d.o.o.' === $d2['marka'], 'bazna iz polja, marka iz brend' );
ok( null === SCJ_Sources::data( $e4 )['sidrena'] && 7.0 === SCJ_Sources::data( $e7 )['sidrena'] && 9.0 === SCJ_Sources::data( $e7 )['redovna'], 'prazna bazna = nema (bez zamjene cijenom); bazna ostaje kad se cijena promijeni' );
ok( 'proizvod-' . $e3 === SCJ_Sources::data( $e3 )['sifra'] && null === SCJ_Sources::data( $e3 )['trenutna'], 'bez šifre: proizvod-ID; bez cijene: trenutna = null' );
ok( '2026-09-10' === $d1['datum'], 'zadani datum 10. 9. 2026.' );
ok( SCJ_Sources::skipped( $t1, $izv[0] ) && ! SCJ_Sources::skipped( $e1, $izv[0] ) && ! in_array( $t1, SCJ_Sources::ids( 'proizvod' ), true ), 'prijevod (_pt_source) se preskače' );
ok( $e1 === SCJ_Sources::id_by_sifra( 'EG-101' ) && 8.9 === SCJ_Sources::find( $t1 )['sidrena'], 'šifra vodi na izvorni zapis; prijevod po ID-u i dalje daje cijenu za prikaz' );

$s1 = t_add_cpt( 'usluga', 'Masaža 60 min', array( 'cijena_usluge' => '50,00 €', 'akcija' => '40', '_scj_sidrena' => '50' ), 'publish', '2026-01-01 00:00:00', 2 );
$s2 = t_add_cpt( 'usluga', 'Pedikura', array( 'cijena_usluge' => 'od 25', '_scj_datum' => '2026-10-01' ), 'publish', '2026-01-01 00:00:00', 1 );
$ds = SCJ_Sources::data( $s1 );
ok( $ds['na_akciji'] && 40.0 === $ds['trenutna'] && 50.0 === $ds['redovna'] && 50.0 === $ds['sidrena'] && 'Akcija' === $ds['akcija_naziv'] && 'sat' === $ds['jedinica'], 'usluga: "50,00 €", akcijska, bazna iz pluginova polja' );
ok( 25.0 === SCJ_Sources::data( $s2 )['trenutna'] && '2026-10-01' === SCJ_Sources::data( $s2 )['datum'], 'usluga: "od 25" i vlastiti datum' );
ok( array( $e4, $e1, $e6, $e2, $e7, $e3 ) === SCJ_Sources::ids( 'proizvod' ) && 2 === count( SCJ_Sources::ids( null, 'usluga' ) ), 'ids(): samo objavljeni, po nazivu, filtriranje po tipu zapisa i vrsti' );

$st = SCJ_Sources::stats();
ok( array( 'ukupno' => 6, 'bez_cijene' => 1, 'bez_bazne' => 1, 'iskljuceno' => 1 ) === $st['proizvod'], 'Status: 6 zapisa, 1 bez cijene, 1 bez bazne, 1 isključen' );

delete_transient( 'scj_lock' );
sleep( 1 );
SCJ_Exporter::publish( 'izvori' );
$pc = file_get_contents( $GLOBALS['T_UP'] . '/cjenici/' . SCJ_Exporter::current( 'proizvodi', 'csv' )['name'] );
$uc = file_get_contents( $GLOBALS['T_UP'] . '/cjenici/' . SCJ_Exporter::current( 'usluge', 'csv' )['name'] );
echo $pc;
$prow = array();
foreach ( array_slice( array_filter( explode( "\n", $pc ) ), 1 ) as $l ) { $r = str_getcsv( $l, ';', '"', '' ); $prow[ $r[0] ] = $r; }
ok( isset( $prow['Krema za ruke 75 ml'], $prow['Sapun lavanda'], $prow['Balzam bez bazne'], $prow['Tonik'] ) && ! isset( $prow['Ulje bez cijene'] ) && ! isset( $prow['Skica proizvoda'] ) && ! isset( $prow['Samo za salone'] ), 'cjenik: bez zapisa bez cijene, skice i isključenog' );
ok( array( 'Krema za ruke 75 ml', 'EG-101', 'Egeria', '', 'kom', '8,90', 'ne', '8,90', '', '', '8,90' ) === $prow['Krema za ruke 75 ml'], 'redak proizvoda iz tuđeg tipa: šifra, marka, jedinica, bazna = cijena' );
ok( '4,20' === $prow['Sapun lavanda'][10] && '' === $prow['Balzam bez bazne'][10], 'bazna iz polja / prazna' );
ok( false !== strpos( $uc, "\"Masaža 60 min\";40,00;da;50,00" ) || false !== strpos( $uc, "Masaža 60 min;40,00;da;50,00" ), 'cjenik usluga: usluga iz tuđeg tipa na akciji' );
ok( 4.5 === (float) SCJ_History::last( 'cpt:' . $e2 )->price, 'objava bilježi povijest pod ključem cpt:ID' );

echo "== Promjena polja -> povijest i objava\n";
unset( $GLOBALS['T_CRON']['scj_publish_now'] );
update_post_meta( $e2, 'cijena', '3,90' );
update_post_meta( $e2, 'naslov_seo', 'nebitno' );
SCJ_Sources::process_dirty();
ok( 3.9 === (float) SCJ_History::last( 'cpt:' . $e2 )->price && wp_next_scheduled( 'scj_publish_now' ), 'nova cijena u povijesti, objava zakazana' );
unset( $GLOBALS['T_CRON']['scj_publish_now'] );
update_post_meta( $e2, 'naslov_seo', 'opet' );
SCJ_Sources::process_dirty();
ok( ! wp_next_scheduled( 'scj_publish_now' ), 'polje koje nije u mapi ne pokreće objavu' );
update_post_meta( $s1, 'akcija', '' );
SCJ_Sources::process_dirty();
$h = SCJ_History::last( 'cpt:' . $s1 );
ok( 50.0 === (float) $h->price && 50.0 === (float) $h->regular, 'kraj akcije zabilježen' );

echo "== Automatska bazna cijena za nove zapise\n";
$n1 = t_add_cpt( 'usluga', 'Nova usluga', array( 'cijena_usluge' => '30' ), 'publish', gmdate( 'Y-m-d H:i:s' ) );
$n2 = t_add_cpt( 'usluga', 'Stara usluga', array( 'cijena_usluge' => '20' ), 'publish', '2026-05-01 10:00:00' );
$n3 = t_add_cpt( 'proizvod', 'Novi proizvod Egeria', array( 'cijena' => '15' ), 'publish', gmdate( 'Y-m-d H:i:s' ) );
$n4 = t_add_cpt( 'usluga', 'Nova bez cijene', array(), 'publish', gmdate( 'Y-m-d H:i:s' ) );
$n5 = t_add_cpt( 'proizvod', 'Postojeći Egeria proizvod', array( 'cijena' => '20', 'bazna_cijena' => '20' ), 'publish', gmdate( 'Y-m-d H:i:s', time() - 30 * 86400 ) );
update_post_meta( $n3, 'bazna_cijena', '15' ); // Stranica kod prve objave kopira cijenu u bazna_cijena.
update_post_meta( $n5, 'cijena', '22' );         // Bazna je postojala prije plugina; mijenja se samo cijena.
foreach ( array( $n1, $n2, $n3, $n4 ) as $nid ) { SCJ_Sources::on_save( $nid, get_post( $nid ) ); }
SCJ_Sources::process_dirty();
ok( '30' === get_post_meta( $n1, '_scj_sidrena' ) && wp_date( 'Y-m-d' ) === get_post_meta( $n1, '_scj_datum' ), 'nova usluga: bazna = cijena, datum = danas' );
ok( '' === get_post_meta( $n2, '_scj_sidrena' ) && '' === get_post_meta( $n4, '_scj_sidrena' ), 'stara usluga i usluga bez cijene: bez automatske bazne' );
ok( '' === get_post_meta( $n3, '_scj_sidrena' ) && wp_date( 'Y-m-d' ) === get_post_meta( $n3, '_scj_datum' ) && 15.0 === SCJ_Sources::data( $n3 )['sidrena'], 'bazna iz polja stranice: upisuje se samo datum' );
ok( '' === get_post_meta( $n5, '_scj_datum' ) && 20.0 === SCJ_Sources::data( $n5 )['sidrena'] && '2026-09-10' === SCJ_Sources::data( $n5 )['datum'], 'bazna iz polja koja je postojala prije: datum se ne dira kod kasnije izmjene' );
update_post_meta( $t1, 'cijena', '9.5' );
SCJ_Sources::process_dirty();
ok( null === SCJ_History::last( 'cpt:' . $t1 ), 'prijevod se ne bilježi u povijest' );

echo "== Kratki kodovi i scj_stavka() za tuđe tipove\n";
ok( false !== strpos( SCJ_Frontend::sc_cijena( array( 'id' => $e2, 'prikaz' => 'sidrena' ) ), 'Cijena na dan 10. 9. 2026.: 4,20 €' ), 'kratki kod po ID-u' );
ok( false !== strpos( SCJ_Frontend::sc_cijena( array( 'sifra' => 'EG-101', 'prikaz' => 'sidrena' ) ), '8,90 €' ) && false !== strpos( SCJ_Frontend::sc_cijena( array( 'sifra' => 'proizvod-' . $e4, 'prikaz' => 'cijena' ) ), '12,00 €' ), 'kratki kod po šifri (polje i zadana proizvod-ID)' );
$GLOBALS['T_CURRENT'] = $e1;
ok( false !== strpos( SCJ_Frontend::sc_cijena( array( 'prikaz' => 'sidrena' ) ), '8,90 €' ), 'bez id-a: trenutni zapis u petlji' );
$GLOBALS['T_CURRENT'] = $u1;
ok( '' === SCJ_Frontend::sc_cijena( array( 'prikaz' => 'sidrena' ) ), 'bez id-a na stavci/stranici koja nije izvor: prazno' );
unset( $GLOBALS['T_CURRENT'] );
$tab = SCJ_Frontend::sc_cjenik( array( 'izvor' => 'usluga' ) );
ok( false !== strpos( $tab, 'Pedikura' ) && false !== strpos( $tab, 'Masaža' ) && false === strpos( $tab, 'Šišanje' ) && strpos( $tab, 'Pedikura' ) < strpos( $tab, 'Masaža' ), '[sidrena_cjenik izvor="usluga"]: samo taj tip, po redoslijedu' );
$all = SCJ_Frontend::sc_cjenik( array( 'vrsta' => 'usluge' ) );
ok( false !== strpos( $all, 'Šišanje' ) && false !== strpos( $all, 'Pedikura' ) && false === strpos( $all, 'Krema' ), '[sidrena_cjenik vrsta="usluge"]: stavke i usluge iz tuđih tipova' );
$sx = scj_stavka( 'EG-101' );
ok( $sx && '8,90 €' === $sx['sidrena_tekst'] && 'cpt:' . $e1 === $sx['item'], 'scj_stavka() po šifri zapisa' );

echo "== Alati: popuni, uvoz\n";
$f = SCJ_Tools::fill_missing( true );
ok( 2 === $f['izvori'], 'popuni (proba): 2 usluge s cijenom bez bazne; proizvodi s baznom iz polja stranice se ne broje' );
SCJ_Tools::fill_missing( false );
ok( '25' === get_post_meta( $s2, '_scj_sidrena' ) && '' === get_post_meta( $e4, '_scj_sidrena' ), 'popuni upisuje samo u pluginovo polje' );
$csvf = $GLOBALS['T_UP'] . '/uvoz.csv';
file_put_contents( $csvf, "vrsta;id;sifra;sidrena_cijena;datum_sidrene_cijene;iskljuci\ncpt;$s2;;22,50;10. 9. 2026.;\ncpt;;EG-101;9,99;;\ncpt;;NEMA;1;;\n;$e4;;5;2026-10-02;da\n" );
$r = SCJ_Tools::import_file( $csvf );
ok( '22.5' === get_post_meta( $s2, '_scj_sidrena' ) && '2026-09-10' === get_post_meta( $s2, '_scj_datum' ), 'uvoz cpt retka: bazna i datum' );
ok( 2 === $r['ok'] && 1 === $r['skip'] && 3 === count( $r['errors'] ) && false !== strpos( implode( ' ', $r['errors'] ), 'promijenite je na zapisu' ), 'uvoz: bazna iz polja stranice se ne prepisuje, nepoznata šifra javlja grešku' );
ok( '2026-10-02' === get_post_meta( $e4, '_scj_datum' ) && '1' === get_post_meta( $e4, '_scj_iskljuci' ) && '' === get_post_meta( $e4, '_scj_sidrena' ), 'uvoz po id-u bez vrste: datum i isključenje, bazna iz polja ostaje' );

echo "== Zapis promjena bazne cijene iz polja stranice\n";
update_option( 'scj_anchor_log', array() );
SCJ_Anchor_Log::before_update( 0, $e2, 'bazna_cijena', '4.0' );
SCJ_Anchor_Log::before_update( 0, $e2, 'cijena', '1' );
$al = get_option( 'scj_anchor_log' );
ok( 1 === count( $al ) && 'sidrena' === $al[0]['k'] && '4.2' === $al[0]['old'], 'izmjena polja bazna_cijena se bilježi, cijena ne' );

echo "\n" . ( $fails ? "NEUSPJELO: $fails" : "SVE PROŠLO" ) . "\n";
exit( $fails ? 1 : 0 );
