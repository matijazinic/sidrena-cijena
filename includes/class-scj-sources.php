<?php
defined( 'ABSPATH' ) || exit;

/**
 * Vlastiti tipovi zapisa kao izvor cijena (npr. "Usluge" ili "Proizvodi" s cijenom u ACF polju).
 *
 * U Postavkama se za tip zapisa odabere vrsta (usluga/proizvod) i meta polja iz kojih se čitaju cijena, šifra,
 * marka... Plugin na te zapise dodaje samo svoja polja (_scj_sidrena, _scj_datum, _scj_akcija_naziv, _scj_iskljuci,
 * _scj_napomena), a cijenu čita tamo gdje je stranica već održava. Jedan zapis = jedan redak cjenika
 * (repeater i varijante nisu izvor).
 *
 * Polje u mapi može biti meta ključ ("cijena"), stalna vrijednost ("=kom", samo za jedinicu i marku) ili niz
 * zamjena odvojen s "|" ("brend|=Egeria": polje brend, a ako je prazno, Egeria).
 *
 * Bazna cijena: iz pluginova polja _scj_sidrena ili iz postojećeg polja stranice ("sidrena"). Prazno polje stranice
 * znači da bazne cijene nema (nema zamjene trenutnom cijenom: bazna se ne smije mijenjati s cijenom).
 *
 * "preskoci": zapisi kojima je neko od tih polja popunjeno ne ulaze u cjenik (npr. prijevodi s poljem _pt_source).
 *
 * Ključ u povijesti cijena: "cpt:<ID>".
 */
class SCJ_Sources {

	const PREFIX = 'cpt:';

	/** Polja mape izvora. */
	const FIELDS = array( 'cijena', 'akcijska', 'sifra', 'jedinica', 'marka', 'barkod', 'kolicina', 'sidrena', 'preskoci' );

	/** Polja u kojima je dopuštena stalna vrijednost ("=kom"). */
	const FIXED = array( 'jedinica', 'marka' );

	/** Pluginova polja na zapisu koja mijenjaju cjenik. */
	const OWN_KEYS = array( '_scj_sidrena', '_scj_datum', '_scj_akcija_naziv', '_scj_iskljuci', '_scj_napomena', '_scj_mjesta' );

	/** @var array<int,bool> Zapisi kojima se promijenila cijena ili polje cjenika (obrada na kraju zahtjeva). */
	private static $dirty = array();

	/** @var bool */
	private static $processing = false;

	/** @var array<int,bool> Zapisi kojima je polje bazne cijene stranice upravo dobilo prvu vrijednost. */
	private static $fresh_anchor = array();

	public static function init() {
		add_action( 'update_post_meta', array( __CLASS__, 'before_update' ), 10, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 99, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_boxes' ) );
		add_action( 'save_post', array( __CLASS__, 'save_box' ), 10, 1 );
	}

	/* ------------------------------------------------------------------ */
	/* Mapa izvora                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Tipovi zapisa koji ne mogu biti izvor.
	 */
	public static function forbidden() {
		return array( 'product', 'product_variation', SCJ_Items::CPT, 'attachment', 'revision', 'nav_menu_item', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles' );
	}

	/**
	 * Izvori iz postavki.
	 *
	 * @return array<int,array>
	 */
	public static function all() {
		$list = SCJ_Settings::get( 'izvori' );
		return is_array( $list ) ? array_values( array_filter( $list, 'is_array' ) ) : array();
	}

	public static function for_post_type( $pt ) {
		foreach ( self::all() as $s ) {
			if ( isset( $s['post_type'] ) && $s['post_type'] === $pt ) {
				return $s;
			}
		}
		return null;
	}

	public static function post_types() {
		return array_values( array_filter( array_column( self::all(), 'post_type' ) ) );
	}

	public static function is_source_post( $id ) {
		$pt = get_post_type( (int) $id );
		return $pt && null !== self::for_post_type( $pt );
	}

	/**
	 * Meta ključevi iz polja mape (bez stalnih vrijednosti).
	 */
	public static function keys_of( $spec_value ) {
		$keys = array();
		foreach ( explode( '|', (string) $spec_value ) as $part ) {
			$part = trim( $part );
			if ( '' !== $part && '=' !== $part[0] ) {
				$keys[] = $part;
			}
		}
		return $keys;
	}

	/**
	 * Svi meta ključevi koje plugin prati na zapisima ovog izvora.
	 */
	public static function watched_keys( array $spec ) {
		$keys = self::OWN_KEYS;
		foreach ( self::FIELDS as $f ) {
			if ( isset( $spec[ $f ] ) ) {
				$keys = array_merge( $keys, self::keys_of( $spec[ $f ] ) );
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Je li ključ polje bazne cijene stranice na ovom zapisu (za zapis promjena bazne cijene).
	 */
	public static function is_anchor_key( $post_id, $meta_key ) {
		$pt   = get_post_type( (int) $post_id );
		$spec = $pt ? self::for_post_type( $pt ) : null;
		return $spec && in_array( $meta_key, self::keys_of( isset( $spec['sidrena'] ) ? $spec['sidrena'] : '' ), true );
	}

	/**
	 * Vrijednost polja mape: prvi neprazni meta ključ ili stalna vrijednost ("=kom").
	 */
	public static function resolve( $id, $spec_value ) {
		foreach ( explode( '|', (string) $spec_value ) as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			if ( '=' === $part[0] ) {
				return trim( substr( $part, 1 ) );
			}
			$v = get_post_meta( $id, $part, true );
			if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
				return trim( (string) $v );
			}
		}
		return '';
	}

	/**
	 * Treba li zapis preskočiti (npr. prijevod): popunjeno je neko od polja iz "preskoci".
	 */
	public static function skipped( $id, array $spec ) {
		foreach ( self::keys_of( isset( $spec['preskoci'] ) ? $spec['preskoci'] : '' ) as $key ) {
			$v = get_post_meta( $id, $key, true );
			if ( ( is_scalar( $v ) && '' !== trim( (string) $v ) && '0' !== (string) $v ) || ( is_array( $v ) && $v ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Podaci                                                               */
	/* ------------------------------------------------------------------ */

	private static function own( $id, $key, $default = '' ) {
		$v = get_post_meta( $id, '_scj_' . $key, true );
		return '' === $v ? $default : $v;
	}

	/**
	 * Referentni datum izvora: 2. 5. 2025. za hranu, piće, kozmetiku... (oznaka "stari" u mapi), inače 10. 9. 2026.
	 */
	public static function reference_date( array $spec ) {
		return ! empty( $spec['stari'] ) ? (string) SCJ_Settings::get( 'stari_datum' ) : (string) SCJ_Settings::get( 'sidreni_datum' );
	}

	/**
	 * Normalizirani podaci zapisa, isti oblik kao SCJ_Items::data().
	 */
	public static function data( $post ) {
		$post = get_post( $post );
		$spec = $post ? self::for_post_type( $post->post_type ) : null;
		if ( ! $spec ) {
			return null;
		}
		$id      = $post->ID;
		$regular = SCJ_Format::parse_price( self::resolve( $id, $spec['cijena'] ) );
		$sale    = SCJ_Format::parse_price( self::resolve( $id, $spec['akcijska'] ) );
		$on_sale = null !== $sale && null !== $regular && $sale < $regular;

		$anchor_keys = self::keys_of( $spec['sidrena'] );
		if ( $anchor_keys ) {
			$anchor = SCJ_Format::parse_price( self::resolve( $id, $spec['sidrena'] ) );
			$opis   = 'iz polja ' . $anchor_keys[0];
		} else {
			$anchor = SCJ_Format::parse_price( self::own( $id, 'sidrena' ) );
			$opis   = '';
		}
		$date = (string) self::own( $id, 'datum' );

		return array(
			'id'           => $id,
			'item'         => self::PREFIX . $id,
			'izvor'        => $post->post_type,
			// Ne get_the_title(): tipografski znakovi bi završili kao HTML entiteti u CSV/XML-u.
			'naziv'        => html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES, 'UTF-8' ),
			'tip'          => 'proizvod' === $spec['tip'] ? 'proizvod' : 'usluga',
			'sifra'        => self::sifra( $id, $spec, $post->post_type ),
			'marka'        => self::resolve( $id, $spec['marka'] ),
			'jedinica'     => self::resolve( $id, $spec['jedinica'] ),
			'kolicina'     => SCJ_Format::parse_price( self::resolve( $id, $spec['kolicina'] ) ),
			'redovna'      => $regular,
			'trenutna'     => $on_sale ? $sale : $regular,
			'na_akciji'    => $on_sale,
			'akcija_naziv' => $on_sale ? self::own( $id, 'akcija_naziv', (string) SCJ_Settings::get( 'naziv_akcije' ) ) : '',
			'akcijska'     => $sale,
			'akcija_od'    => '',
			'akcija_do'    => '',
			'sidrena'      => $anchor,
			'sidrena_opis' => $opis,
			'datum'        => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : self::reference_date( $spec ),
			'barkod'       => self::resolve( $id, $spec['barkod'] ),
			'dostupno'     => true,
			'iskljuci'     => '1' === (string) self::own( $id, 'iskljuci', '0' ),
			'napomena'     => (string) self::own( $id, 'napomena' ),
			'mjesta'       => (string) self::own( $id, 'mjesta' ),
		);
	}

	private static function sifra( $id, array $spec, $pt ) {
		$v = self::resolve( $id, $spec['sifra'] );
		return '' === $v ? $pt . '-' . $id : $v;
	}

	/**
	 * Objavljeni zapisi izvora (ID-jevi), po redoslijedu i nazivu.
	 *
	 * @param string|null $post_type samo taj tip zapisa.
	 * @param string|null $tip       usluga|proizvod.
	 */
	public static function ids( $post_type = null, $tip = null ) {
		$types = array();
		foreach ( self::all() as $s ) {
			if ( ( ! $post_type || $s['post_type'] === $post_type ) && ( ! $tip || $s['tip'] === $tip ) ) {
				$types[] = $s['post_type'];
			}
		}
		if ( ! $types ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'      => $types,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
				'no_found_rows'  => true,
			)
		);
		if ( $ids && function_exists( 'update_postmeta_cache' ) ) {
			update_postmeta_cache( $ids ); // Jedan upit za sva polja umjesto jednog po zapisu.
		}
		return array_values(
			array_filter(
				$ids,
				function ( $id ) {
					$spec = self::for_post_type( get_post_type( $id ) );
					return $spec && ! self::skipped( $id, $spec );
				}
			)
		);
	}

	/**
	 * Retci za cjenik (bez isključenih i bez zapisa bez cijene).
	 */
	public static function rows() {
		foreach ( self::ids() as $id ) {
			$d = self::data( $id );
			if ( ! $d || $d['iskljuci'] || null === $d['trenutna'] ) {
				continue;
			}
			yield $d;
		}
	}

	/**
	 * ID zapisa po šifri (polje šifre iz mape ili zadana "<tip>-<ID>"), ili 0.
	 */
	public static function id_by_sifra( $sifra ) {
		$sifra = trim( (string) $sifra );
		if ( '' === $sifra ) {
			return 0;
		}
		foreach ( self::all() as $s ) {
			foreach ( self::keys_of( $s['sifra'] ) as $key ) {
				$ids = get_posts(
					array(
						'post_type'      => $s['post_type'],
						'post_status'    => 'publish',
						'posts_per_page' => 20,
						'fields'         => 'ids',
						'no_found_rows'  => true,
						'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
							array(
								'key'   => $key,
								'value' => $sifra,
							),
						),
					)
				);
				// Prijevodi nose istu šifru: vrijedi izvorni zapis.
				foreach ( $ids as $id ) {
					if ( ! self::skipped( $id, $s ) ) {
						return (int) $id;
					}
				}
			}
			$prefix = $s['post_type'] . '-';
			if ( 0 === strpos( $sifra, $prefix ) && ctype_digit( substr( $sifra, strlen( $prefix ) ) ) ) {
				$id = (int) substr( $sifra, strlen( $prefix ) );
				if ( get_post_type( $id ) === $s['post_type'] ) {
					return $id;
				}
			}
		}
		return 0;
	}

	/**
	 * Zapis po ID-ju ili šifri (kratki kodovi, scj_stavka()).
	 */
	public static function find( $id = 0, $sifra = '' ) {
		$id = (int) $id;
		if ( ! $id && '' !== trim( (string) $sifra ) ) {
			$id = self::id_by_sifra( $sifra );
		}
		return ( $id && self::is_source_post( $id ) ) ? self::data( $id ) : null;
	}

	/**
	 * Brojevi za Status: po tipu zapisa ukupno objavljenih, bez cijene, s cijenom bez bazne, isključenih.
	 *
	 * @return array<string,array{ukupno:int,bez_cijene:int,bez_bazne:int,iskljuceno:int}>
	 */
	public static function stats() {
		$out = array();
		foreach ( self::all() as $s ) {
			$n = array(
				'ukupno'     => 0,
				'bez_cijene' => 0,
				'bez_bazne'  => 0,
				'iskljuceno' => 0,
			);
			foreach ( self::ids( $s['post_type'] ) as $id ) {
				$d = self::data( $id );
				if ( ! $d ) {
					continue;
				}
				$n['ukupno']++;
				if ( $d['iskljuci'] ) {
					$n['iskljuceno']++;
				} elseif ( null === $d['trenutna'] ) {
					$n['bez_cijene']++;
				} elseif ( null === $d['sidrena'] ) {
					$n['bez_bazne']++;
				}
			}
			$out[ $s['post_type'] ] = $n;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Promjene: povijest, automatska bazna cijena, objava                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Prije izmjene polja: polje bazne cijene stranice koje je bilo prazno sad dobiva prvu vrijednost.
	 */
	public static function before_update( $meta_id, $object_id, $meta_key, $value ) {
		if ( self::is_anchor_key( $object_id, $meta_key ) && is_scalar( $value ) && '' !== trim( (string) $value ) && '' === trim( (string) get_post_meta( $object_id, $meta_key, true ) ) ) {
			self::$fresh_anchor[ (int) $object_id ] = true;
		}
	}

	public static function on_meta( $meta_id, $object_id, $meta_key, $value = '' ) {
		if ( self::$processing ) {
			return;
		}
		if ( 'added_post_meta' === current_filter() && self::is_anchor_key( $object_id, $meta_key ) && is_scalar( $value ) && '' !== trim( (string) $value ) ) {
			self::$fresh_anchor[ (int) $object_id ] = true;
		}
		$pt   = get_post_type( (int) $object_id );
		$spec = $pt ? self::for_post_type( $pt ) : null;
		if ( $spec && in_array( $meta_key, self::watched_keys( $spec ), true ) ) {
			self::mark( $object_id );
		}
	}

	public static function on_save( $post_id, $post ) {
		if ( ! self::$processing && $post && null !== self::for_post_type( $post->post_type ) ) {
			self::mark( $post_id );
		}
	}

	public static function on_status( $new, $old, $post ) {
		if ( $new !== $old && ! self::$processing && $post && null !== self::for_post_type( $post->post_type ) ) {
			self::mark( $post->ID );
		}
	}

	/**
	 * Obrada na kraju zahtjeva: polja se spremaju jedno po jedno (cijena, pa akcijska...), a u povijest ide
	 * samo konačno stanje.
	 */
	private static function mark( $post_id ) {
		if ( ! self::$dirty ) {
			add_action( 'shutdown', array( __CLASS__, 'process_dirty' ) );
		}
		self::$dirty[ (int) $post_id ] = true;
	}

	public static function process_dirty() {
		$ids         = array_keys( self::$dirty );
		self::$dirty = array();
		if ( ! $ids ) {
			return;
		}
		self::$processing = true;
		foreach ( $ids as $id ) {
			self::process( $id );
		}
		self::$processing   = false;
		self::$fresh_anchor = array();
		SCJ_Scheduler::queue_publish(); // Izmijenjeni cjenik mora biti objavljen do 11:00 na dan izmjene.
		SCJ_Rest::flush();
	}

	private static function process( $id ) {
		$post = get_post( $id );
		$spec = $post ? self::for_post_type( $post->post_type ) : null;
		if ( ! $spec || 'publish' !== $post->post_status || self::skipped( $post->ID, $spec ) ) {
			return;
		}
		self::maybe_auto_anchor( $post );
		$d = self::data( $post );
		SCJ_History::record( $d['item'], $d['redovna'], $d['trenutna'] );
	}

	/**
	 * Novi zapis (objavljen nakon referentnog datuma): bazna cijena = cijena pri prvom uvrštenju, datum = taj dan.
	 * Kad baznu cijenu drži polje stranice, upisuje se samo datum, i to samo kad to polje upravo dobije prvu
	 * vrijednost. Zapisi koji su baznu cijenu imali prije instalacije plugina zadržavaju referentni datum.
	 */
	private static function maybe_auto_anchor( WP_Post $post ) {
		$spec = self::for_post_type( $post->post_type );
		if ( SCJ_Items::$no_auto_anchor || ! SCJ_Settings::get( 'auto_nova_sidrena' ) || ! $spec ) {
			return;
		}
		if ( ! SCJ_Items::published_after( $post, self::reference_date( $spec ) ) ) {
			return;
		}
		$d = self::data( $post );
		if ( null === $d['redovna'] ) {
			return;
		}
		$own_anchor = '' === $d['sidrena_opis'];
		if ( $own_anchor && null === $d['sidrena'] ) {
			update_post_meta( $post->ID, '_scj_sidrena', (string) $d['redovna'] );
			update_post_meta( $post->ID, '_scj_datum', wp_date( 'Y-m-d' ) );
		} elseif ( ! $own_anchor && isset( self::$fresh_anchor[ $post->ID ] ) && null !== $d['sidrena'] && '' === (string) get_post_meta( $post->ID, '_scj_datum', true ) ) {
			update_post_meta( $post->ID, '_scj_datum', wp_date( 'Y-m-d' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Okvir na zapisu                                                      */
	/* ------------------------------------------------------------------ */

	public static function meta_boxes( $post_type ) {
		if ( null !== self::for_post_type( $post_type ) ) {
			add_meta_box( 'scj_izvor_podaci', 'Bazna cijena i cjenik', array( __CLASS__, 'render_box' ), $post_type, 'normal', 'default' );
		}
	}

	private static function code( $spec_value ) {
		$keys = self::keys_of( $spec_value );
		return $keys ? '<code>' . esc_html( $keys[0] ) . '</code>' : '';
	}

	public static function render_box( $post ) {
		$spec = self::for_post_type( $post->post_type );
		if ( ! $spec ) {
			return;
		}
		wp_nonce_field( 'scj_izvor_save', 'scj_izvor_nonce' );
		$d     = self::data( $post );
		$f     = function ( $k ) use ( $post ) {
			return esc_attr( get_post_meta( $post->ID, '_scj_' . $k, true ) );
		};
		$ref   = SCJ_Format::date_hr( self::reference_date( $spec ) );
		$price = null === $d['redovna'] ? 'nije upisana (zapis nije u cjeniku)' : SCJ_Format::money( $d['redovna'] );
		SCJ_Items::box_css();
		if ( self::skipped( $post->ID, $spec ) ) {
			echo '<p><strong>Ovaj zapis nije u cjeniku</strong> jer ima popunjeno polje ' . self::code( $spec['preskoci'] ) . ' (npr. prijevod). Cjenik koristi izvorni zapis.</p>'; // phpcs:ignore
		}
		echo '<p>Cijena iz polja ' . self::code( $spec['cijena'] ) . ': <strong>' . esc_html( $price ) . '</strong>'; // phpcs:ignore
		if ( $d['na_akciji'] ) {
			echo ', akcijska iz polja ' . self::code( $spec['akcijska'] ) . ': <strong>' . esc_html( SCJ_Format::money( $d['akcijska'] ) ) . '</strong>'; // phpcs:ignore
		}
		echo '</p><div class="scj-grid">';
		if ( '' !== $d['sidrena_opis'] ) {
			echo '<p><label>Bazna cijena</label><strong>' . esc_html( null === $d['sidrena'] ? 'nema' : SCJ_Format::money( $d['sidrena'] ) ) . '</strong>';
			echo '<span class="desc">Bazna cijena ' . esc_html( $d['sidrena_opis'] ) . '. Mijenja se u polju stranice, ne ovdje.</span></p>';
		} else {
			echo '<p><label for="scj_sidrena">Bazna cijena €</label><input type="text" name="scj[sidrena]" id="scj_sidrena" value="' . $f( 'sidrena' ) . '" inputmode="decimal">'; // phpcs:ignore
			echo '<span class="desc">Redovna cijena na dan ' . esc_html( $ref ) . ', bez akcije. Kasnije izmjene se bilježe.</span></p>';
		}
		echo '<p><label for="scj_datum">Datum bazne cijene</label><input type="date" name="scj[datum]" id="scj_datum" value="' . $f( 'datum' ) . '">'; // phpcs:ignore
		echo '<span class="desc">Prazno = ' . esc_html( $ref ) . ' Za zapise koji tad nisu bili u ponudi upišite datum prve ponude.</span></p>';
		if ( self::keys_of( $spec['akcijska'] ) ) {
			echo '<p><label for="scj_akcija_naziv">Naziv akcije</label><input type="text" name="scj[akcija_naziv]" id="scj_akcija_naziv" value="' . $f( 'akcija_naziv' ) . '" placeholder="' . esc_attr( SCJ_Settings::get( 'naziv_akcije' ) ) . '"></p>'; // phpcs:ignore
		}
		echo '<p><label for="scj_napomena">Napomena uz cijenu (prikaz)</label><input type="text" name="scj[napomena]" id="scj_napomena" value="' . $f( 'napomena' ) . '" placeholder="npr. po m²"></p>'; // phpcs:ignore
		echo '</div>';
		echo '<p><label><input type="checkbox" name="scj[iskljuci]" value="1" ' . checked( $d['iskljuci'], true, false ) . '> Ne uključuj u javni cjenik</label></p>';
		$mjesta_html = SCJ_Items::locations_field( $d['mjesta'] );
		if ( '' !== $mjesta_html ) {
			echo '<p><strong>Prodaje se u</strong><br>' . $mjesta_html . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '<p class="description">Kratki kod: <code>[sidrena_cijena id="' . (int) $post->ID . '" prikaz="sidrena"]</code> ispod cijene na stranici. U predlošku ovog tipa zapisa radi i bez id-a.</p>';
	}

	public static function save_box( $post_id ) {
		if ( ! isset( $_POST['scj_izvor_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['scj_izvor_nonce'] ) ), 'scj_izvor_save' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$spec = self::for_post_type( get_post_type( $post_id ) );
		if ( ! $spec ) {
			return;
		}
		$in     = isset( $_POST['scj'] ) && is_array( $_POST['scj'] ) ? wp_unslash( $_POST['scj'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$fields = array(
			'datum'    => 'date',
			'napomena' => 'text',
		);
		// Bez polja u obrascu (bazna iz polja stranice) pluginova bazna cijena ostaje kakva jest.
		if ( isset( $in['sidrena'] ) && ! self::keys_of( $spec['sidrena'] ) ) {
			$fields['sidrena'] = 'price';
		}
		if ( isset( $in['akcija_naziv'] ) ) {
			$fields['akcija_naziv'] = 'text';
		}
		foreach ( $fields as $key => $type ) {
			update_post_meta( $post_id, '_scj_' . $key, SCJ_Items::clean( isset( $in[ $key ] ) ? $in[ $key ] : '', $type ) );
		}
		update_post_meta( $post_id, '_scj_iskljuci', empty( $in['iskljuci'] ) ? '0' : '1' );
		$mjesta = SCJ_Items::locations_value( isset( $in['mjesta'] ) ? $in['mjesta'] : null );
		if ( null !== $mjesta ) {
			update_post_meta( $post_id, '_scj_mjesta', $mjesta );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Postavke                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Tipovi zapisa koji se mogu odabrati.
	 *
	 * @return array<string,string> naziv => oznaka
	 */
	public static function candidates() {
		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $pt ) {
			// Samo tipovi koje posjetitelji vide (bez narudžbi, kupona i sl.).
			if ( ( $pt->public || $pt->publicly_queryable ) && ! in_array( $pt->name, self::forbidden(), true ) ) {
				$out[ $pt->name ] = $pt->label . ' (' . $pt->name . ')';
			}
		}
		return $out;
	}

	private static function clean_spec( $value, $allow_fixed ) {
		$parts = array();
		foreach ( explode( '|', (string) $value ) as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			if ( '=' === $part[0] ) {
				if ( $allow_fixed && '' !== sanitize_text_field( substr( $part, 1 ) ) ) {
					$parts[] = '=' . sanitize_text_field( substr( $part, 1 ) );
				}
				continue;
			}
			$key = preg_replace( '/[^A-Za-z0-9_\-\.:]/', '', $part );
			if ( '' !== $key ) {
				$parts[] = $key;
			}
		}
		return implode( '|', $parts );
	}

	/**
	 * Sanitizacija popisa izvora (iz SCJ_Settings::sanitize()).
	 *
	 * @return array<int,array>
	 */
	public static function sanitize( $rows ) {
		$out  = array();
		$seen = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$pt = isset( $row['post_type'] ) ? sanitize_key( $row['post_type'] ) : '';
			if ( '' === $pt || isset( $seen[ $pt ] ) || in_array( $pt, self::forbidden(), true ) ) {
				continue;
			}
			if ( function_exists( 'post_type_exists' ) && ! post_type_exists( $pt ) ) {
				continue;
			}
			$s = array(
				'post_type'   => $pt,
				'tip'         => ( isset( $row['tip'] ) && 'proizvod' === $row['tip'] ) ? 'proizvod' : 'usluga',
				'stari'       => empty( $row['stari'] ) ? 0 : 1,
			);
			foreach ( self::FIELDS as $f ) {
				$s[ $f ] = self::clean_spec( isset( $row[ $f ] ) ? wp_unslash( $row[ $f ] ) : '', in_array( $f, self::FIXED, true ) );
			}
			if ( '' === $s['cijena'] ) {
				if ( function_exists( 'add_settings_error' ) ) {
					add_settings_error( SCJ_Settings::OPTION, 'scj_izvor_' . $pt, 'Tip zapisa "' . $pt . '" nije spremljen kao izvor: upišite polje s cijenom.' );
				}
				continue;
			}
			$seen[ $pt ] = true;
			$out[]       = $s;
		}
		return $out;
	}

	/**
	 * Meta ključevi zapisa ovog tipa (za prijedloge u Postavkama), najviše $limit, bez skrivenih (_ključ).
	 */
	public static function meta_keys( $pt, $limit = 50 ) {
		global $wpdb;
		$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT pm.meta_key FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = %s AND pm.meta_key NOT LIKE %s ORDER BY pm.meta_key LIMIT %d", $pt, $wpdb->esc_like( '_' ) . '%', (int) $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( 'strval', (array) $keys );
	}

	/**
	 * Kratki opis izvora za Postavke: broj zapisa i primjer.
	 */
	public static function sample( array $spec ) {
		$ids     = self::ids( $spec['post_type'] );
		$priced  = 0;
		$example = '';
		foreach ( $ids as $id ) {
			$d = self::data( $id );
			if ( $d && null !== $d['trenutna'] ) {
				$priced++;
				if ( '' === $example ) {
					$example = $d['naziv'] . ' = ' . SCJ_Format::money( $d['trenutna'] ) . ( null !== $d['sidrena'] ? ', bazna ' . SCJ_Format::money( $d['sidrena'] ) : ', bez bazne cijene' );
				}
			}
		}
		$n   = count( $ids );
		$msg = 'Objavljeno ' . $n . ' ' . SCJ_Format::plural( $n, 'zapis', 'zapisa', 'zapisa' ) . ', s cijenom ' . $priced . '.';
		return $msg . ( '' !== $example ? ' Primjer: ' . $example . '.' : '' );
	}

	/**
	 * Odjeljak "Vlastiti tipovi zapisa" na stranici Postavke.
	 */
	public static function render_settings() {
		$o     = SCJ_Settings::OPTION . '[izvori]';
		$cands = self::candidates();
		$rows  = self::all();
		$rows[] = array( 'post_type' => '' ); // Prazan red za dodavanje.

		echo '<h2>Vlastiti tipovi zapisa</h2>';
		echo '<p style="max-width:1000px">Ako stranica već ima svoj tip zapisa s cijenom (npr. "Usluge" ili "Proizvodi" s cijenom u ACF polju), odaberite ga ovdje i upišite ime polja s cijenom. Cijenu tada ne treba upisivati drugi put: plugin je čita iz tog polja, a na zapis dodaje okvir "Bazna cijena i cjenik". Jedan zapis je jedan redak cjenika. Ponavljajuća polja (repeater) i grupe polja nisu podržani. Zapisi bez cijene ne ulaze u cjenik.</p>';
		echo '<p style="max-width:1000px">U polje upišite ime polja (meta ključ). Za jedinicu i marku može i stalna vrijednost sa znakom = (npr. <code>=kom</code>), ili oboje odvojeno s | (npr. <code>brend|=Egeria</code>: marka iz polja brend, a ako je prazno, Egeria).</p>';

		foreach ( $rows as $i => $r ) {
			$v   = function ( $k ) use ( $r ) {
				return isset( $r[ $k ] ) ? (string) $r[ $k ] : '';
			};
			$n   = function ( $k ) use ( $o, $i ) {
				return esc_attr( $o . '[' . $i . '][' . $k . ']' );
			};
			$pt  = $v( 'post_type' );
			$lst = '' !== $pt ? 'scj-keys-' . $pt : '';
			echo '<fieldset class="scj-izvor" style="max-width:1000px;border:1px solid #dcdcde;background:#fff;padding:10px 14px;margin:0 0 12px">';
			echo '<legend style="font-weight:600;padding:0 4px">' . ( '' === $pt ? 'Dodaj tip zapisa' : esc_html( isset( $cands[ $pt ] ) ? $cands[ $pt ] : $pt ) ) . '</legend>';
			if ( '' !== $pt ) {
				echo '<p class="description" style="margin-top:0">' . esc_html( self::sample( $r ) ) . '</p>';
			}
			echo '<div class="scj-izvor-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:8px 16px">';
			echo '<label>Tip zapisa<br><select name="' . $n( 'post_type' ) . '" class="scj-izvor-pt"><option value="">' . ( '' === $pt ? '- odaberite -' : '- ukloni -' ) . '</option>'; // phpcs:ignore
			foreach ( $cands as $name => $label ) {
				echo '<option value="' . esc_attr( $name ) . '" ' . selected( $pt, $name, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label>';
			echo '<label>Vrsta<br><select name="' . $n( 'tip' ) . '"><option value="usluga">Usluga</option><option value="proizvod" ' . selected( $v( 'tip' ), 'proizvod', false ) . '>Proizvod</option></select></label>'; // phpcs:ignore
			$fields = array(
				'cijena'       => array( 'Cijena (obavezno)', 's PDV-om, u eurima' ),
				'akcijska'     => array( 'Akcijska cijena', 'prazno = nema akcija' ),
				'sifra'        => array( 'Šifra', 'prazno = ' . ( '' === $pt ? 'tip' : $pt ) . '-ID' ),
				'jedinica'     => array( 'Jedinica mjere', 'npr. =kom ili =sat' ),
				'marka'        => array( 'Marka', 'samo za proizvode' ),
				'barkod'       => array( 'Barkod', 'samo za proizvode' ),
				'kolicina'     => array( 'Neto količina', 'samo za proizvode' ),
				'sidrena'      => array( 'Bazna cijena', 'prazno = upisuje se u okviru na zapisu' ),
				'preskoci'     => array( 'Preskoči zapise s poljem', 'npr. _pt_source za prijevode' ),
			);
			foreach ( $fields as $k => $def ) {
				echo '<label>' . esc_html( $def[0] ) . '<br><input type="text" class="scj-izvor-key" name="' . $n( $k ) . '" value="' . esc_attr( $v( $k ) ) . '" ' . ( $lst ? 'list="' . esc_attr( $lst ) . '"' : '' ) . ' placeholder="' . esc_attr( $def[1] ) . '" style="width:100%"></label>'; // phpcs:ignore
			}
			echo '</div>';
			echo '<p style="margin:10px 0 0"><label><input type="checkbox" name="' . $n( 'stari' ) . '" value="1" ' . checked( ! empty( $r['stari'] ), true, false ) . '> Hrana, piće, kozmetika, sredstva za čišćenje, toaletne potrepštine ili proizvodi za kućanstvo (bazna cijena na dan ' . esc_html( SCJ_Format::date_hr( (string) SCJ_Settings::get( 'stari_datum' ) ) ) . ')</label></p>'; // phpcs:ignore
			echo '</fieldset>';
		}
		echo '<p class="description" style="max-width:1000px">Bazna cijena se ne smije mijenjati kad se promijeni cijena. Ako je stranica drži u svom polju, upišite ga pod "Bazna cijena": prazno polje znači da zapis nema baznu cijenu. Prazno "Bazna cijena" = plugin je upisuje sam (cijena kod prve objave, ako je uključeno "Novi proizvodi"). "Preskoči zapise s poljem": zapisi kojima je to polje popunjeno ne ulaze u cjenik, npr. prijevodi na druge jezike (Phox Translate: <code>_pt_source</code>).</p>';

		foreach ( array_keys( $cands ) as $name ) {
			echo '<datalist id="scj-keys-' . esc_attr( $name ) . '">';
			foreach ( self::meta_keys( $name ) as $key ) {
				echo '<option value="' . esc_attr( $key ) . '">';
			}
			echo '</datalist>';
		}
		?>
		<script>
		document.addEventListener( 'change', function ( e ) {
			if ( ! e.target.classList || ! e.target.classList.contains( 'scj-izvor-pt' ) ) {
				return;
			}
			var box = e.target.closest( '.scj-izvor' );
			box.querySelectorAll( '.scj-izvor-key' ).forEach( function ( el ) {
				el.setAttribute( 'list', 'scj-keys-' + e.target.value );
			} );
		} );
		</script>
		<?php
	}
}
