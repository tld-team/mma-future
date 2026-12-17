<?php
namespace MMAF\DataEngine\Admin;

use MMAF\DataEngine\Services\Upcoming\Editor;
use MMAF\DataEngine\Services\Upcoming\Importer;
use MMAF\DataEngine\Services\Upcoming\Repository;
use MMAF\DataEngine\Services\Upcoming\Results;
use MMAF\DataEngine\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CalendarPage {
	public static function register(): void {
		add_action( 'admin_post_mmaf_calendar_preview', array( self::class, 'handle_preview' ) );
		add_action( 'admin_post_mmaf_calendar_confirm', array( self::class, 'handle_confirm' ) );
		add_action( 'admin_post_mmaf_calendar_save', array( self::class, 'handle_save' ) );
		add_action( 'admin_post_mmaf_calendar_toggle_bout', array( self::class, 'handle_toggle_bout' ) );
		add_action( 'wp_ajax_mmaf_calendar_fighter_search', array( self::class, 'fighter_search' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
	}

	public static function enqueue_assets( string $hook ): void {
		if ( 'mma-future_page_mmaf-calendar' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'mmaf-calendar-admin', plugins_url( 'assets/admin-calendar.css', MMAF_PLUGIN_FILE ), array(), MMAF_PLUGIN_VERSION );
		wp_enqueue_script( 'mmaf-calendar-admin-linking', plugins_url( 'assets/admin-calendar-linking.js', MMAF_PLUGIN_FILE ), array(), MMAF_PLUGIN_VERSION, true );
		wp_localize_script( 'mmaf-calendar-admin-linking', 'mmafCalendarLinking', array(
			'endpoint' => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'mmaf_calendar_fighter_search' ),
		) );
	}

	public static function fighter_search(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_send_json_error( array( 'message' => 'Forbidden' ), 403 );
		}
		check_ajax_referer( 'mmaf_calendar_fighter_search' );
		$query = sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) );
		if ( strlen( $query ) < 2 ) {
			wp_send_json_success( array( 'items' => array() ) );
		}
		global $wpdb;
		$tables = \MMAF\DataEngine\Migrations\Schema::table_names();
		$like = '%' . $wpdb->esc_like( $query ) . '%';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT f.id,f.display_name FROM {$tables['fighters']} f INNER JOIN {$wpdb->posts} p ON p.ID=f.wp_post_id WHERE f.deleted_soft=0 AND f.is_public=1 AND f.tracking_mode='normal' AND p.post_status='publish' AND f.display_name LIKE %s ORDER BY CASE WHEN f.display_name LIKE %s THEN 0 ELSE 1 END,f.display_name LIMIT 20",
			$like,
			$query . '%'
		), ARRAY_A ) ?: array();
		wp_send_json_success( array( 'items' => array_map( static fn( array $row ): array => array( 'id' => (int) $row['id'], 'name' => $row['display_name'] ), $rows ) ) );
	}

	public static function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Nemate dozvolu za ovu stranicu.', 'mma-future-data-engine' ) );
		}
		$repo = new Repository();
		$view = sanitize_key( $_GET['view'] ?? 'events' );
		$event = 'edit' === $view ? $repo->find_event( absint( $_GET['event_id'] ?? 0 ) ) : null;
		?>
		<div class="wrap mmaf-calendar-admin">
			<h1>Kalendar događaja</h1>
			<?php self::notice(); ?>
			<nav class="nav-tab-wrapper">
				<a class="nav-tab <?php echo 'events' === $view ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=mmaf-calendar' ) ); ?>">Događaji</a>
				<a class="nav-tab <?php echo in_array( $view, array( 'new', 'edit' ), true ) ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=mmaf-calendar&view=new' ) ); ?>">Dodaj događaj</a>
				<a class="nav-tab <?php echo 'import' === $view ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=mmaf-calendar&view=import' ) ); ?>">ZIP import</a>
				<a class="nav-tab <?php echo 'history' === $view ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=mmaf-calendar&view=history' ) ); ?>">Istorija uvoza</a>
				<a class="nav-tab <?php echo 'results' === $view ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=mmaf-calendar&view=results' ) ); ?>">Rezultati na čekanju</a>
			</nav>
			<?php
			if ( in_array( $view, array( 'new', 'edit' ), true ) ) {
				self::event_form( $event );
			} elseif ( 'import' === $view ) {
				self::import_view();
			} elseif ( 'history' === $view ) {
				self::history( $repo );
			} elseif ( 'results' === $view ) {
				self::pending_results( $repo );
			} else {
				self::events( $repo );
			}
			?>
		</div>
		<?php
	}

	public static function handle_preview(): void {
		self::authorize( 'mmaf_calendar_preview' );
		if ( empty( $_FILES['bundle']['tmp_name'] ) || UPLOAD_ERR_OK !== (int) $_FILES['bundle']['error'] ) {
			self::redirect_error( 'ZIP fajl nije primljen.' );
		}
		try {
			$directory = self::private_directory();
			$token = wp_generate_password( 32, false, false );
			$path = $directory . '/' . $token . '.zip';
			if ( ! move_uploaded_file( $_FILES['bundle']['tmp_name'], $path ) ) {
				throw new \RuntimeException( 'Upload nije moguće sačuvati.' );
			}
			$package = ( new Importer() )->inspect_zip( $path );
			$preview = ( new Importer() )->preview( $package );
			set_transient( self::transient_key( $token ), array( 'path' => $path, 'hash' => $package['bundle_hash'], 'preview' => $preview ), HOUR_IN_SECONDS );
			wp_safe_redirect( admin_url( 'admin.php?page=mmaf-calendar&view=import&preview=' . rawurlencode( $token ) ) );
			exit;
		} catch ( \Throwable $error ) {
			self::redirect_error( $error->getMessage() );
		}
	}

	/** Tells the admin what the import just queued for followers, so sending is never a silent side effect. */
	private static function notification_notice( int $import_id ): string {
		if ( ! \MMAF\DataEngine\Services\Notifications\Config::feature_enabled() ) { return ''; }
		$summary = ( new \MMAF\DataEngine\Services\Notifications\Repository() )->import_summary( $import_id );
		if ( ! $summary['new_bouts'] && ! $summary['off_bouts'] && ! $summary['quiet_bouts'] ) { return ' Obaveštenja: nema novih borbi ni izmena za povezane borce.'; }
		// Each fight is announced to its followers once; later changes are only recorded, except that readers who asked for a reminder hear about a cancellation or postponement.
		$parts = array( sprintf( 'nove borbe: %d (pratilaca: %d)', $summary['new_bouts'], $summary['followers'] ) );
		if ( $summary['off_bouts'] ) { $parts[] = sprintf( 'otkazane ili odložene: %d (mejl samo za %d čitalaca sa podsetnikom)', $summary['off_bouts'], $summary['reminder_owners'] ); }
		if ( $summary['quiet_bouts'] ) { $parts[] = sprintf( 'ostale izmene: %d (zabeležene, bez mejla)', $summary['quiet_bouts'] ); }
		$text = ' Obaveštenja — ' . implode( ', ', $parts ) . '.';
		if ( ! $summary['followers'] && ! $summary['reminder_owners'] ) { return $text . ' Nikome ne ide mejl.'; }
		return $text . ( \MMAF\DataEngine\Services\Notifications\Config::sending_paused() ? ' Slanje je pauzirano (MMA Future → Notifications), mejlovi čekaju u redu.' : ' Mejlovi kreću u narednom minutu.' );
	}

	public static function handle_confirm(): void {
		self::authorize( 'mmaf_calendar_confirm' );
		$token = sanitize_text_field( wp_unslash( $_POST['preview_token'] ?? '' ) );
		$stored = get_transient( self::transient_key( $token ) );
		if ( ! is_array( $stored ) || empty( $stored['path'] ) ) {
			self::redirect_error( 'Pregled je istekao. Učitajte paket ponovo.' );
		}
		try {
			$package = ( new Importer() )->inspect_zip( $stored['path'] );
			if ( ! hash_equals( (string) $stored['hash'], (string) $package['bundle_hash'] ) ) {
				throw new \RuntimeException( 'Paket se promenio nakon pregleda.' );
			}
			$result = ( new Importer() )->apply( $package, get_current_user_id() );
			delete_transient( self::transient_key( $token ) );
			wp_delete_file( $stored['path'] );
			wp_safe_redirect( admin_url( 'admin.php?page=mmaf-calendar&view=history&mmaf_notice=' . rawurlencode( $result['idempotent'] ? 'Paket je već bio uvezen; podaci nisu menjani.' : 'Paket je uspešno uvezen.' . self::notification_notice( (int) $result['import_id'] ) ) ) );
			exit;
		} catch ( \Throwable $error ) {
			self::redirect_error( $error->getMessage() );
		}
	}

	public static function handle_save(): void {
		self::authorize( 'mmaf_calendar_save' );
		try {
			$id = ( new Editor() )->save_event( $_POST, get_current_user_id() );
			wp_safe_redirect( admin_url( 'admin.php?page=mmaf-calendar&view=edit&event_id=' . $id . '&mmaf_notice=' . rawurlencode( 'Događaj je sačuvan.' ) ) );
			exit;
		} catch ( \Throwable $error ) {
			self::redirect_error( $error->getMessage(), 'new' );
		}
	}

	public static function handle_toggle_bout(): void {
		self::authorize( 'mmaf_calendar_toggle_bout' );
		( new Editor() )->set_bout_hidden( absint( $_POST['bout_id'] ?? 0 ), ! empty( $_POST['hidden'] ) );
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=mmaf-calendar' ) );
		exit;
	}

	private static function events( Repository $repo ): void {
		$events = $repo->admin_events();
		?><div class="mmaf-calendar-admin__section"><h2>Događaji</h2><p>Najave su odvojene od kanonskih rezultata i rangiranja.</p>
		<table class="widefat striped"><thead><tr><th>Datum</th><th>Naziv</th><th>Promocija</th><th>Poreklo</th><th>Status</th><th>Parovi</th><th></th></tr></thead><tbody>
		<?php foreach ( $events as $event ) : $full = $repo->find_event( (int) $event['id'] ); ?>
			<tr><td><?php echo esc_html( $event['event_date'] ); ?></td><td><strong><?php echo esc_html( $event['title'] ); ?></strong></td><td><?php echo esc_html( $event['promotion'] ?: '—' ); ?></td><td><?php echo esc_html( $event['is_manual'] ? 'Ručno' : 'Tapology' ); ?></td><td><?php echo esc_html( $event['hidden'] ? 'Sakriven' : $event['status'] ); ?></td><td><?php echo esc_html( (string) count( $full['bouts'] ?? array() ) ); ?></td><td><a href="<?php echo esc_url( admin_url( 'admin.php?page=mmaf-calendar&view=edit&event_id=' . (int) $event['id'] ) ); ?>">Uredi</a></td></tr>
		<?php endforeach; ?>
		<?php if ( ! $events ) : ?><tr><td colspan="7">Još nema kalendarskih događaja.</td></tr><?php endif; ?>
		</tbody></table></div><?php
	}

	private static function event_form( ?array $event ): void {
		$manual_bouts = array_filter( $event['bouts'] ?? array(), static fn( array $bout ): bool => ! empty( $bout['is_manual'] ) );
		$lines = array_map( static fn( array $bout ): string => implode( ' | ', array( $bout['fighter_a_name'], $bout['fighter_b_name'], $bout['weight_class'] ?? '', $bout['fighter_a_url'] ?? '', $bout['fighter_b_url'] ?? '', $bout['stable_id'] ?? '' ) ), $manual_bouts );
		$source = $event ? json_decode( (string) $event['source_json'], true ) : array();
		?><div class="mmaf-calendar-admin__section"><h2><?php echo $event ? 'Uredi događaj' : 'Novi događaj'; ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mmaf_calendar_save"><input type="hidden" name="event_id" value="<?php echo esc_attr( (string) ( $event['id'] ?? 0 ) ); ?>"><?php wp_nonce_field( 'mmaf_calendar_save' ); ?>
			<table class="form-table"><tbody>
			<?php self::field( 'title', 'Naziv', $event['title'] ?? '', true, $source['title'] ?? null, $event ); ?>
			<?php self::field( 'promotion', 'Promocija', $event['promotion'] ?? '', false, $source['promotion'] ?? null, $event ); ?>
			<?php self::field( 'event_date', 'Datum', $event['event_date'] ?? '', true, $source['date'] ?? null, $event, 'date' ); ?>
			<?php self::field( 'source_time_text', 'Vreme', $event['source_time_text'] ?? '', false, $source['source_time_text'] ?? null, $event ); ?>
			<?php self::field( 'source_timezone', 'Izvorna zona', $event['source_timezone'] ?? '', false, $source['source_timezone'] ?? null, $event ); ?>
			<?php self::field( 'venue', 'Mesto', $event['venue'] ?? '', false, $source['venue'] ?? null, $event ); ?>
			<?php self::field( 'location', 'Lokacija', $event['location'] ?? '', false, $source['location'] ?? null, $event ); ?>
			<?php self::field( 'source_url', 'Tapology URL', $event['source_url'] ?? '', false, $source['source_url'] ?? null, $event, 'url' ); ?>
			<tr><th><label for="mmaf-status">Status</label></th><td><select id="mmaf-status" name="status"><?php foreach ( array( 'draft' => 'Nacrt', 'published' => 'Objavljeno', 'postponed' => 'Odloženo', 'cancelled' => 'Otkazano' ) as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $event['status'] ?? 'draft', $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></td></tr>
			<tr><th>Obuhvat</th><td><label><input type="checkbox" name="scope_confirmed" value="1" <?php checked( ! empty( $event['scope_confirmed'] ) ); ?>> Potvrđujem da događaj i ručno dodati parovi pripadaju profesionalnom MMA obuhvatu.</label></td></tr>
			<tr><th>Vidljivost</th><td><label><input type="checkbox" name="hidden" value="1" <?php checked( ! empty( $event['hidden'] ) ); ?>> Sakrij događaj</label></td></tr>
			<tr><th><label for="mmaf-bouts">Ručni parovi</label></th><td><textarea id="mmaf-bouts" name="bouts" rows="8" class="large-text code"><?php echo esc_textarea( implode( "\n", $lines ) ); ?></textarea><p class="description">Jedan red: Borac A | Borac B | kategorija | URL A | URL B | sačuvani ID. Poslednju vrednost postojećeg reda ne menjajte; ona čuva vezu sa podsetnicima. Tapology URL povezuje javni profil iz baze.</p></td></tr>
			<?php if ( $manual_bouts ) : ?><tr><th>Kanonski borci</th><td><p class="description">Pretražite i izaberite javni profil. Sačuvani kanonski ID ima prednost nad URL povezivanjem. Novi ručni red prvo sačuvajte, pa ga zatim povežite.</p><?php foreach ( $manual_bouts as $bout ) : $stable_id = (string) $bout['stable_id']; ?><fieldset class="mmaf-calendar-fighter-links"><legend><strong><?php echo esc_html( $bout['fighter_a_name'] . ' vs ' . $bout['fighter_b_name'] ); ?></strong></legend><?php foreach ( array( 'a', 'b' ) as $side ) : $fighter_id = absint( $bout[ 'fighter_' . $side . '_id' ] ?? 0 ); $fighter_name = $fighter_id ? self::fighter_name( $fighter_id ) : ''; ?><div class="mmaf-calendar-fighter-link" data-mmaf-fighter-link><label><?php echo esc_html( 'Borac ' . strtoupper( $side ) ); ?><input type="search" class="regular-text" value="<?php echo esc_attr( $fighter_name ); ?>" placeholder="Pretraži javne borce" autocomplete="off" data-mmaf-fighter-search></label><input type="hidden" name="manual_fighter_ids[<?php echo esc_attr( $stable_id ); ?>][<?php echo esc_attr( $side ); ?>]" value="<?php echo esc_attr( (string) $fighter_id ); ?>" data-mmaf-fighter-id><button type="button" class="button button-small" data-mmaf-fighter-clear>Ukloni vezu</button><div class="mmaf-calendar-fighter-results" role="listbox" data-mmaf-fighter-results></div></div><?php endforeach; ?></fieldset><?php endforeach; ?></td></tr><?php endif; ?>
			</tbody></table><?php submit_button( $event ? 'Sačuvaj izmene' : 'Dodaj događaj' ); ?>
		</form>
		<?php if ( $event && $event['bouts'] ) : ?><h3>Program</h3><table class="widefat striped"><thead><tr><th>#</th><th>Par</th><th>Poreklo</th><th>Status</th><th>Vidljivost</th></tr></thead><tbody><?php foreach ( $event['bouts'] as $bout ) : ?><tr><td><?php echo esc_html( $bout['bout_order'] ); ?></td><td><?php echo esc_html( $bout['fighter_a_name'] . ' vs ' . $bout['fighter_b_name'] ); ?></td><td><?php echo $bout['is_manual'] ? 'Ručno' : 'Tapology'; ?></td><td><?php echo esc_html( $bout['status'] ); ?></td><td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="mmaf_calendar_toggle_bout"><input type="hidden" name="bout_id" value="<?php echo esc_attr( $bout['id'] ); ?>"><input type="hidden" name="hidden" value="<?php echo $bout['hidden'] ? '0' : '1'; ?>"><?php wp_nonce_field( 'mmaf_calendar_toggle_bout' ); ?><button class="button button-small"><?php echo $bout['hidden'] ? 'Prikaži' : 'Sakrij'; ?></button></form></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
		</div><?php
	}

	private static function import_view(): void {
		$token = sanitize_text_field( wp_unslash( $_GET['preview'] ?? '' ) );
		$stored = $token ? get_transient( self::transient_key( $token ) ) : null;
		?><div class="mmaf-calendar-admin__section"><h2>Kontrolisani ZIP import</h2><p>Paket se prvo proverava i prikazuje bez izmene baze. Pokrivenost se ažurira tek nakon potvrđenog, potpunog uvoza.</p>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="mmaf_calendar_preview"><?php wp_nonce_field( 'mmaf_calendar_preview' ); ?><input type="file" name="bundle" accept=".zip,application/zip" required><?php submit_button( 'Pregledaj paket', 'secondary', 'submit', false ); ?></form>
		<?php if ( is_array( $stored ) ) : $preview = $stored['preview']; ?><div class="mmaf-calendar-admin__preview"><h3>Pregled promena</h3><table class="widefat striped"><thead><tr><th></th><th>Novo</th><th>Promenjeno</th><th>Nepromenjeno</th><th>Pregled</th><th>Starije</th></tr></thead><tbody><tr><th>Događaji</th><td><?php echo (int) $preview['events']['new']; ?></td><td><?php echo (int) $preview['events']['changed']; ?></td><td><?php echo (int) $preview['events']['unchanged']; ?></td><td><?php echo (int) $preview['events']['review']; ?></td><td><?php echo (int) $preview['events']['stale']; ?></td></tr><tr><th>Parovi</th><td><?php echo (int) $preview['bouts']['new']; ?></td><td><?php echo (int) $preview['bouts']['changed']; ?></td><td><?php echo (int) $preview['bouts']['unchanged']; ?></td><td><?php echo (int) $preview['bouts']['review']; ?></td><td>—</td></tr></tbody></table><p>Zaštićena ručna polja: <strong><?php echo (int) $preview['protected_fields']; ?></strong>. Mogući duplikati: <strong><?php echo count( $preview['possible_duplicates'] ); ?></strong>.</p><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="mmaf_calendar_confirm"><input type="hidden" name="preview_token" value="<?php echo esc_attr( $token ); ?>"><?php wp_nonce_field( 'mmaf_calendar_confirm' ); ?><?php submit_button( 'Potvrdi uvoz', 'primary', 'submit', false ); ?></form></div><?php endif; ?>
		</div><?php
	}

	private static function history( Repository $repo ): void {
		?><div class="mmaf-calendar-admin__section"><h2>Istorija uvoza</h2><table class="widefat striped"><thead><tr><th>ID</th><th>Run</th><th>Period</th><th>Zona</th><th>Pokrivenost</th><th>Status</th><th>Završeno</th></tr></thead><tbody><?php foreach ( $repo->import_history() as $row ) : ?><tr><td><?php echo (int) $row['id']; ?></td><td><code><?php echo esc_html( $row['run_id'] ); ?></code></td><td><?php echo esc_html( $row['coverage_from'] . ' — ' . $row['coverage_to'] ); ?></td><td><?php echo esc_html( $row['coverage_timezone'] ); ?></td><td><?php echo $row['coverage_complete'] ? 'Potpuna' : 'Delimična'; ?></td><td><?php echo esc_html( $row['status'] ); ?></td><td><?php echo esc_html( $row['finished_at'] ?: '—' ); ?></td></tr><?php endforeach; ?></tbody></table></div><?php
	}

	/**
	 * Past calendar events of the last 30 days whose results are not complete, oldest first: what the next results scrape should reach.
	 * Read only; the public calendar shows the same states.
	 */
	private static function pending_results( Repository $repo ): void {
		$zone = new \DateTimeZone( \MMAF\DataEngine\Services\Upcoming\CalendarService::DEFAULT_TIMEZONE );
		$today = new \DateTimeImmutable( 'today', $zone );
		$events = array_values( array_filter(
			$repo->public_events_between( $today->modify( '-30 days' )->format( 'Y-m-d' ), $today->modify( '-1 day' )->format( 'Y-m-d' ) ),
			static fn( array $event ): bool => 'postponed' !== $event['status']
		) );
		$ages = array();
		foreach ( $events as $event ) {
			$ages[ (int) $event['id'] ] = (int) ( new \DateTimeImmutable( (string) $event['event_date'], $zone ) )->diff( $today )->days;
		}
		$open = array_filter( ( new Results() )->attach( $events, $ages ), static fn( array $event ): bool => 'final' !== $event['result']['state'] );
		$labels = array( 'pending' => 'Čeka rezultate', 'partial' => 'Delimično', 'none' => 'Bez rezultata (' . Results::NO_RESULT_AFTER_DAYS . '+ dana)' );
		?><div class="mmaf-calendar-admin__section"><h2>Rezultati na čekanju</h2>
		<p>Prošli događaji iz kalendara (poslednjih 30 dana) čiji rezultati još nisu kompletni. Rezultati stižu isključivo iz redovnog results importa i povezuju se po Tapology ID-ju; kalendar ih prikazuje čim import završi. Događaj koji planer ne otvara može se ciljano proveriti sa <code>--force-recheck-event</code>. Ručno dodati događaji bez Tapology ID-ja nikad ne dobijaju rezultat.</p>
		<?php if ( ! $open ) : ?><p><strong>Svi prošli događaji iz poslednjih 30 dana imaju kompletne rezultate.</strong></p><?php else : ?>
		<table class="widefat striped"><thead><tr><th>Datum</th><th>Događaj</th><th>Stanje</th><th>Borbe sa rezultatom</th><th>Dana od događaja</th><th>Tapology</th></tr></thead><tbody>
		<?php foreach ( $open as $event ) :
			$known = count( array_filter( $event['bouts'], static fn( array $bout ): bool => ! empty( $bout['result']['known'] ) ) );
			?><tr><td><?php echo esc_html( (string) $event['event_date'] ); ?></td><td><a href="<?php echo esc_url( admin_url( 'admin.php?page=mmaf-calendar&view=edit&event_id=' . (int) $event['id'] ) ); ?>"><?php echo esc_html( (string) $event['title'] ); ?></a></td><td><?php echo esc_html( $labels[ $event['result']['state'] ] ?? $event['result']['state'] ); ?></td><td><?php echo esc_html( $known . ' / ' . count( $event['bouts'] ) ); ?></td><td><?php echo (int) $ages[ (int) $event['id'] ]; ?></td><td><?php if ( $event['source_event_id'] ) : ?><code><?php echo esc_html( (string) $event['source_event_id'] ); ?></code><?php endif; ?><?php if ( $event['source_url'] ) : ?> <a href="<?php echo esc_url( (string) $event['source_url'] ); ?>" target="_blank" rel="noopener noreferrer">↗</a><?php endif; ?><?php if ( ! $event['source_event_id'] ) : ?>ručni događaj<?php endif; ?></td></tr>
		<?php endforeach; ?></tbody></table><?php endif; ?></div><?php
	}

	private static function field( string $name, string $label, $value, bool $required, $source_value, ?array $event, string $type = 'text' ): void {
		?><tr><th><label for="mmaf-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $label ); ?></label></th><td><input id="mmaf-<?php echo esc_attr( $name ); ?>" type="<?php echo esc_attr( $type ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" class="regular-text" <?php echo $required ? 'required' : ''; ?>><?php if ( $event && ! $event['is_manual'] ) : ?><p class="description">Izvor: <?php echo esc_html( null === $source_value || '' === $source_value ? 'prazno' : (string) $source_value ); ?> · <label><input type="checkbox" name="reset_source[<?php echo esc_attr( $name ); ?>]" value="1"> Vrati na izvor</label></p><?php endif; ?></td></tr><?php
	}

	private static function fighter_name( int $fighter_id ): string {
		global $wpdb;
		$table = \MMAF\DataEngine\Migrations\Schema::table_names()['fighters'];
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT display_name FROM $table WHERE id=%d", $fighter_id ) );
	}

	private static function notice(): void {
		if ( ! empty( $_GET['mmaf_notice'] ) ) { echo '<div class="notice notice-success"><p>' . esc_html( wp_unslash( $_GET['mmaf_notice'] ) ) . '</p></div>'; }
		if ( ! empty( $_GET['mmaf_error'] ) ) { echo '<div class="notice notice-error"><p>' . esc_html( wp_unslash( $_GET['mmaf_error'] ) ) . '</p></div>'; }
	}

	private static function authorize( string $action ): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) { wp_die( 'Nedozvoljeno.', '', array( 'response' => 403 ) ); }
		check_admin_referer( $action );
	}

	private static function private_directory(): string {
		$uploads = wp_get_upload_dir();
		$directory = trailingslashit( $uploads['basedir'] ) . 'mma-future-private/upcoming';
		if ( ! wp_mkdir_p( $directory ) ) { throw new \RuntimeException( 'Privatni direktorijum nije dostupan.' ); }
		if ( ! is_file( $directory . '/.htaccess' ) ) { file_put_contents( $directory . '/.htaccess', "Deny from all\n" ); }
		if ( ! is_file( $directory . '/index.php' ) ) { file_put_contents( $directory . '/index.php', "<?php http_response_code(404); exit;\n" ); }
		return $directory;
	}

	private static function transient_key( string $token ): string { return 'mmaf_cal_' . get_current_user_id() . '_' . preg_replace( '/[^A-Za-z0-9]/', '', $token ); }
	private static function redirect_error( string $message, string $view = 'import' ): void { wp_safe_redirect( admin_url( 'admin.php?page=mmaf-calendar&view=' . $view . '&mmaf_error=' . rawurlencode( $message ) ) ); exit; }
}
