<?php
defined( 'ABSPATH' ) || exit;

/**
 * Postavke plugina (jedna opcija, polje ključeva).
 */
class SCJ_Settings {

	const OPTION = 'scj_settings';

	/** @var array|null */
	private static $cache = null;

	public static function defaults() {
		return array(
			// Podaci o prodajnom objektu (ulaze u naziv datoteke).
			'naziv_trgovca'        => get_bloginfo( 'name' ),
			'oib'                  => '',
			'maticni_broj'         => '',
			'sva_mjesta'           => 0,
			'oblik_objekta'        => ( class_exists( 'WooCommerce' ) ? 'webshop' : '' ), // Ministarstvo: za web trgovinu npr. "webshop".
			'adresa'               => '',
			'oznaka'               => '',
			// Više prodajnih mjesta (1.4.0): prvo mjesto su tri ključa iznad (id "glavni"), ostala su ovdje.
			'zasebni_cjenici'      => 0,
			'dodatna_mjesta'       => array(),

			// Sidrena cijena.
			'sidreni_datum'        => '2026-09-10',
			'stari_datum'          => '2025-05-02',
			'stare_kategorije'     => array(),
			'auto_nova_sidrena'    => 1,

			// Prikaz.
			'prikazi_sidrenu'      => 1,
			'oznaka_sidrene'       => 'Cijena na dan {datum}:',
			'prikazi_najnizu'      => 1,
			'oznaka_najnize'       => 'Najniža cijena u zadnjih 30 dana prije sniženja:',
			'naziv_akcije'         => 'Akcija',

			// Izvori podataka (WooCommerce).
			'marka_izvor'          => 'auto',
			'marka_zadana'         => '',
			'barkod_meta'          => '',
			'jedinica_zadana'      => 'kom',
			'virtualni_kao_usluge' => 0,

			// Vlastiti tipovi zapisa kao izvor cijena (SCJ_Sources).
			'izvori'               => array(),

			// Objava.
			'formati'              => array( 'csv', 'xml' ),
			// Rano: WP-Cron se pokreće tek posjetom, pa bilo koji posjet (i bot) između 1 i 8 sati objavi cjenik.
			// Ne u ponoć, jer WooCommerce tada pokreće i završava zakazane akcije.
			'vrijeme_objave'       => '01:00',
			'decimalni_separator'  => ',',
			'csv_bom'              => 0,
			'zadrzi_dana'          => 35,
			'email_upozorenja'     => get_option( 'admin_email' ),
			'cron_kljuc'           => '',

			'obrisi_pri_deinstalaciji' => 0,
		);
	}

	public static function ensure_defaults() {
		$current = get_option( self::OPTION, array() );
		if ( ! is_array( $current ) ) {
			$current = array();
		}
		$merged = array_merge( self::defaults(), $current );
		if ( empty( $merged['cron_kljuc'] ) ) {
			$merged['cron_kljuc'] = wp_generate_password( 24, false, false );
		}
		update_option( self::OPTION, $merged, false );
		self::$cache = null;
	}

	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return self::$cache;
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function update( array $values ) {
		$merged = array_merge( self::all(), $values );
		update_option( self::OPTION, $merged, false );
		self::$cache = null;
	}

	public static function flush_cache() {
		self::$cache = null;
	}

	/**
	 * Sanitizacija unosa sa stranice postavki.
	 */
	public static function sanitize( $input ) {
		$d   = self::all();
		$out = $d;
		if ( ! is_array( $input ) ) {
			return $out;
		}

		foreach ( array( 'naziv_trgovca', 'oib', 'maticni_broj', 'oblik_objekta', 'adresa', 'oznaka', 'oznaka_sidrene', 'oznaka_najnize', 'naziv_akcije', 'marka_izvor', 'marka_zadana', 'barkod_meta', 'jedinica_zadana', 'cron_kljuc' ) as $k ) {
			if ( isset( $input[ $k ] ) ) {
				$out[ $k ] = sanitize_text_field( wp_unslash( $input[ $k ] ) );
			}
		}

		foreach ( array( 'sidreni_datum', 'stari_datum' ) as $k ) {
			if ( isset( $input[ $k ] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $input[ $k ] ) ) {
				$out[ $k ] = $input[ $k ];
			}
		}

		if ( isset( $input['vrijeme_objave'] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $input['vrijeme_objave'] ) ) {
			$out['vrijeme_objave'] = $input['vrijeme_objave'];
		}

		$out['decimalni_separator'] = ( isset( $input['decimalni_separator'] ) && '.' === $input['decimalni_separator'] ) ? '.' : ',';
		$out['zadrzi_dana']         = isset( $input['zadrzi_dana'] ) ? max( 16, min( 400, absint( $input['zadrzi_dana'] ) ) ) : $d['zadrzi_dana'];
		$out['email_upozorenja']    = isset( $input['email_upozorenja'] ) ? sanitize_email( $input['email_upozorenja'] ) : $d['email_upozorenja'];

		if ( isset( $input['nacin_mjesta'] ) ) {
			$out['sva_mjesta']      = 'sva' === $input['nacin_mjesta'] ? 1 : 0;
			$out['zasebni_cjenici'] = 'zasebno' === $input['nacin_mjesta'] ? 1 : 0;
			unset( $input['sva_mjesta'] );
		} elseif ( isset( $input['zasebni_cjenici'] ) ) {
			$out['zasebni_cjenici'] = empty( $input['zasebni_cjenici'] ) ? 0 : 1;
		}
		if ( isset( $input['dodatna_mjesta'] ) ) {
			$out['dodatna_mjesta'] = self::sanitize_locations( $input['dodatna_mjesta'], $out );
		}
		$keep_sva = isset( $input['nacin_mjesta'] ) ? $out['sva_mjesta'] : null;

		foreach ( array( 'sva_mjesta', 'auto_nova_sidrena', 'prikazi_sidrenu', 'prikazi_najnizu', 'csv_bom', 'virtualni_kao_usluge', 'obrisi_pri_deinstalaciji' ) as $k ) {
			$out[ $k ] = empty( $input[ $k ] ) ? 0 : 1;
		}

		if ( null !== $keep_sva ) {
			$out['sva_mjesta'] = $keep_sva;
		}

		$formati = isset( $input['formati'] ) ? array_intersect( (array) $input['formati'], array( 'csv', 'xml' ) ) : array();
		$out['formati'] = $formati ? array_values( $formati ) : array( 'csv' );

		$out['stare_kategorije'] = isset( $input['stare_kategorije'] ) ? array_map( 'absint', (array) $input['stare_kategorije'] ) : array();
		$out['izvori']           = isset( $input['izvori'] ) ? SCJ_Sources::sanitize( $input['izvori'] ) : $d['izvori'];

		if ( empty( $out['cron_kljuc'] ) ) {
			$out['cron_kljuc'] = wp_generate_password( 24, false, false );
		}

		self::$cache = null;
		return $out;
	}

	/**
	 * Dodatna prodajna mjesta iz obrasca: trajni id, prazni redovi se brišu, duplikati (adresa + oznaka) odbijaju.
	 *
	 * @param mixed $rows Redovi iz obrasca.
	 * @param array $all  Ostale (već očišćene) postavke, zbog usporedbe s prvim mjestom.
	 * @return array<int,array{id:string,oblik:string,adresa:string,oznaka:string,aktivno:int}>
	 */
	public static function sanitize_locations( $rows, array $all ) {
		$out  = array();
		$seen = array( self::location_key( (string) $all['adresa'], (string) $all['oznaka'] ) => true );
		$ids  = array( 'glavni' => true );
		$max  = 1;
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			if ( is_array( $r ) && isset( $r['id'] ) && preg_match( '/^m(\d+)$/', (string) $r['id'], $m ) ) {
				$max = max( $max, (int) $m[1] );
			}
		}
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$l = array(
				'id'      => isset( $r['id'] ) ? sanitize_key( $r['id'] ) : '',
				'oblik'   => isset( $r['oblik'] ) ? sanitize_text_field( wp_unslash( $r['oblik'] ) ) : '',
				'adresa'  => isset( $r['adresa'] ) ? sanitize_text_field( wp_unslash( $r['adresa'] ) ) : '',
				'oznaka'  => isset( $r['oznaka'] ) ? sanitize_text_field( wp_unslash( $r['oznaka'] ) ) : '',
				'aktivno' => empty( $r['aktivno'] ) ? 0 : 1,
			);
			if ( '' === $l['oblik'] && '' === $l['adresa'] && '' === $l['oznaka'] ) {
				continue; // Prazan red = brisanje ili ništa dodano.
			}
			$key = self::location_key( $l['adresa'], $l['oznaka'] );
			if ( isset( $seen[ $key ] ) ) {
				if ( function_exists( 'add_settings_error' ) ) {
					add_settings_error( self::OPTION, 'scj_mjesto_dup', 'Prodajno mjesto "' . $l['adresa'] . ', ' . $l['oznaka'] . '" je upisano dvaput, drugi red nije spremljen. Svako mjesto treba drugu adresu ili oznaku.' );
				}
				continue;
			}
			if ( '' === $l['id'] || isset( $ids[ $l['id'] ] ) || ! preg_match( '/^m\d+$/', $l['id'] ) ) {
				$l['id'] = 'm' . ( ++$max );
			}
			$seen[ $key ]     = true;
			$ids[ $l['id'] ] = true;
			$out[]            = $l;
		}
		return $out;
	}

	private static function location_key( $adresa, $oznaka ) {
		return strtolower( trim( preg_replace( '/\s+/u', ' ', $adresa ) ) ) . '|' . strtolower( trim( $oznaka ) );
	}

	/**
	 * Način objave: "jedno" (jedno prodajno mjesto), "sva" (isti cjenik za sva mjesta) ili "zasebno" (cjenik po mjestu).
	 */
	public static function mode() {
		if ( self::get( 'sva_mjesta' ) ) {
			return 'sva';
		}
		return ( self::get( 'zasebni_cjenici' ) && count( self::locations( true ) ) > 1 ) ? 'zasebno' : 'jedno';
	}

	/**
	 * Prodajna mjesta: prvo iz postojećih ključeva (id "glavni", uvijek aktivno), pa dodatna.
	 *
	 * @param bool $active_only samo aktivna.
	 * @return array<int,array{id:string,oblik:string,adresa:string,oznaka:string,aktivno:int}>
	 */
	public static function locations( $active_only = false ) {
		$list = array(
			array(
				'id'      => 'glavni',
				'oblik'   => (string) self::get( 'oblik_objekta' ),
				'adresa'  => (string) self::get( 'adresa' ),
				'oznaka'  => (string) self::get( 'oznaka' ),
				'aktivno' => 1,
			),
		);
		foreach ( (array) self::get( 'dodatna_mjesta' ) as $l ) {
			if ( is_array( $l ) && ! empty( $l['id'] ) && ( ! $active_only || ! empty( $l['aktivno'] ) ) ) {
				$list[] = array_merge(
					array(
						'oblik'   => '',
						'adresa'  => '',
						'oznaka'  => '',
						'aktivno' => 0,
					),
					$l
				);
			}
		}
		return $list;
	}

	/**
	 * Mjesta za koja se objavljuje zaseban skup datoteka: u načinu "zasebno" sva aktivna, inače null (jedan skup).
	 */
	public static function publish_locations() {
		return 'zasebno' === self::mode() ? self::locations( true ) : null;
	}

	/**
	 * Prodajno mjesto po id-u ili oznaci, ili null.
	 */
	public static function location( $id_or_oznaka ) {
		foreach ( self::locations() as $l ) {
			if ( $l['id'] === $id_or_oznaka || ( '' !== (string) $id_or_oznaka && $l['oznaka'] === $id_or_oznaka ) ) {
				return $l;
			}
		}
		return null;
	}

	/**
	 * Popis nedostajućih obveznih postavki (za upozorenja).
	 */
	public static function missing() {
		$missing = array();
		if ( '' === trim( (string) self::get( 'oib' ) ) && '' === trim( (string) self::get( 'maticni_broj' ) ) ) {
			$missing[] = 'OIB ili matični broj';
		}
		if ( self::get( 'sva_mjesta' ) ) {
			return $missing;
		}
		$list = 'zasebno' === self::mode() ? self::locations( true ) : array_slice( self::locations(), 0, 1 );
		foreach ( $list as $i => $l ) {
			$of = 0 === $i ? 'prodajnog objekta' : 'prodajnog mjesta ' . ( '' !== $l['oznaka'] ? $l['oznaka'] : ( $i + 1 ) . '.' );
			foreach ( array( 'oblik' => 'oblik', 'adresa' => 'adresa', 'oznaka' => 'oznaka' ) as $k => $label ) {
				if ( '' === trim( (string) $l[ $k ] ) ) {
					$missing[] = $label . ' ' . $of;
				}
			}
		}
		return $missing;
	}
}
