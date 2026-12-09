<?php
namespace MMAF\DataEngine\Admin;

use MMAF\DataEngine\Services\Community\Avatars;
use MMAF\DataEngine\Services\Community\Config;
use MMAF\DataEngine\Services\Community\FanLists;
use MMAF\DataEngine\Services\Community\FanRanking;
use MMAF\DataEngine\Services\Community\Reputation;
use MMAF\DataEngine\Services\Notifications\FollowersReport;
use MMAF\DataEngine\Services\Community\Profiles;
use MMAF\DataEngine\Services\Community\Schema;
use MMAF\DataEngine\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Reader profiles: who has one, and the two moderation actions a profile can need (hide it, remove its photo). */
final class CommunityPage {
	private const PAGE_SLUG = 'mmaf-community';
	private const PER_PAGE  = 50;
	/** Not "mmaf_": admin POSTs with that prefix take the canonical write guard, which has nothing to do with profiles. */
	private const ACTION = 'mmafc_profile_moderate';
	private const AREAS_ACTION = 'mmafc_community_areas';
	/** What each area turns on, in the order they build on each other. */
	private const AREA_LABELS = array(
		'profiles' => array( 'Profili', 'Profil čitaoca, javna strana /fan/{handle}/ i tabovi naloga.' ),
		'fan'        => array( 'Fan liste', 'My rankings (zvanični muški i ženski Top 30 koji se boduje, proširenje do 100 bez poena, neograničene privatne liste po kategorijama, poster), prikaz Fans na rang listi i fan rang na strani borca. Traži profile.' ),
		'reputation' => array( 'Kredibilitet i nivoi', 'XP, Scout nivoi i bedž na profilu; uz fan liste i props na liste. Traži šemu 1.21.0.' ),
		'comments'   => array( 'Komentari', 'Diskusija ispod članaka, sa glasovima gore/dole i prijavom. Pišu samo čitaoci sa profilom; stari WordPress obrazac je tada zatvoren za sve osim moderatora.' ),
	);
	private const EXPORT_ACTION = 'mmafc_community_export';
	private const SETTINGS_ACTION = 'mmafc_community_settings';
	private const RECHECK_ACTION  = 'mmafc_fan_recheck';
	private const CONVERT_ACTION  = 'mmafc_fan_convert';
	/** Why a reader's list does or does not count, as FanLists::standing() names it. */
	private const STANDING_LABELS = array(
		'counts'  => 'Računa se',
		'waiting' => 'Čeka starost naloga',
		'no_list' => 'Nema listu',
		'staff'   => 'Nalog osoblja (ne računa se)',
		'email'   => 'Email nije potvrđen',
		'hidden'  => 'Skriven profil',
		'shadow'  => 'Isključen iz rangiranja',
		'recheck' => 'Sačuvana pre nego što je nalog ispunio uslove: pokrenite proveru lista',
		'stale'   => 'Nije menjana godinu dana (ne računa se dok je vlasnik ne osveži)',
		'private' => 'Privatna lista kategorije',
	);

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'moderate' ) );
		add_action( 'admin_post_' . self::AREAS_ACTION, array( self::class, 'save_areas' ) );
		add_action( 'admin_post_' . self::EXPORT_ACTION, array( self::class, 'export' ) );
		add_action( 'admin_post_' . self::SETTINGS_ACTION, array( self::class, 'save_settings' ) );
		add_action( 'admin_post_' . self::RECHECK_ACTION, array( self::class, 'recheck' ) );
		add_action( 'admin_post_' . self::CONVERT_ACTION, array( self::class, 'convert' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
		echo '<div class="wrap"><h1>Zajednica</h1>';
		if ( ! Config::schema_ready() ) { echo '<div class="notice notice-warning"><p>Tabele zajednice još ne postoje. Pokrenite migraciju baze na šemu ' . esc_html( Config::SCHEMA_VERSION ) . '.</p></div></div>'; return; }
		if ( ! Config::feature_enabled() ) { self::render_disabled(); }
		elseif ( ! Config::area_enabled( 'profiles' ) ) { echo '<div class="notice notice-info"><p>Profili su isključeni prekidačem ispod.</p></div>'; }
		if ( ! empty( $_GET['mmafc_done'] ) ) { echo '<div class="notice notice-success is-dismissible"><p>Izmena je sačuvana.</p></div>'; }
		if ( isset( $_GET['mmafc_converted'] ) ) { $left = absint( $_GET['mmafc_converted'] ); echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $left ? 'Podela starih Top 10 lista je u toku; ostalo je još ' . $left . '. Pokrenite je ponovo.' : 'Sve stare Top 10 liste su podeljene na mušku i žensku listu.' ) . '</p></div>'; }
		if ( isset( $_GET['mmafc_rechecked'] ) ) { $changed = absint( $_GET['mmafc_rechecked'] ); echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $changed ? 'Provera lista je izmenila ' . $changed . ( 1 === $changed ? ' listu.' : ' lista.' ) : 'Provera lista: sve liste su već imale tačan status.' ) . '</p></div>'; }
		self::render_areas();
		self::render_settings();

		global $wpdb;
		$table  = Schema::tables()['profiles'];
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$paged  = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$where  = '1=1';
		$args   = array();
		if ( '' !== $search ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$where = '(p.handle LIKE %s OR p.display_name LIKE %s OR u.user_email LIKE %s)';
			$args  = array( $like, $like, $like );
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and a fixed WHERE template.
		$count_sql = "SELECT COUNT(*) FROM {$table} p LEFT JOIN {$wpdb->users} u ON u.ID=p.user_id WHERE {$where}";
		$total     = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) );
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT p.*, u.user_email, u.user_registered FROM {$table} p LEFT JOIN {$wpdb->users} u ON u.ID=p.user_id WHERE {$where} ORDER BY p.created_at DESC, p.id DESC LIMIT %d OFFSET %d", array_merge( $args, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) ) ), ARRAY_A ) ?: array();
		$levels    = Config::reputation_schema_ready();
		$summary   = $wpdb->get_row( "SELECT COUNT(*) AS profiles, SUM(avatar_path<>'') AS photos, SUM(bio<>'') AS bios, SUM(status='hidden') AS hidden FROM {$table}", ARRAY_A ) ?: array();
		// phpcs:enable
		?>
		<p>Javni profili čitalaca. Skriven profil se ne prikazuje posetiocima, a vlasnik i dalje može da ga uređuje. Profil isključen iz rangiranja ostaje javan i vlasnik ništa ne primećuje, ali se njegove liste i props koje daje ne računaju.</p>
		<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::EXPORT_ACTION ), self::EXPORT_ACTION ) ); ?>">Izvezi profile (CSV)</a></p>
		<div style="display:grid;grid-template-columns:repeat(4,minmax(150px,1fr));gap:12px;max-width:960px;margin:16px 0">
			<?php foreach ( array( 'Profila' => $summary['profiles'] ?? 0, 'Sa fotografijom' => $summary['photos'] ?? 0, 'Sa biografijom' => $summary['bios'] ?? 0, 'Skrivenih' => $summary['hidden'] ?? 0 ) as $label => $value ) : ?>
				<div class="card" style="margin:0;padding:12px 16px"><h2 style="margin:0"><?php echo esc_html( (string) (int) $value ); ?></h2><p style="margin:4px 0 0"><?php echo esc_html( $label ); ?></p></div>
			<?php endforeach; ?>
		</div>
		<form method="get" style="margin:12px 0">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
			<label class="screen-reader-text" for="mmafc-search">Pretraga profila</label>
			<input type="search" id="mmafc-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Handle, ime ili email">
			<button class="button">Pretraži</button>
			<?php if ( '' !== $search ) : ?><a class="button-link" style="margin-left:8px" href="<?php echo esc_url( self::page_url() ); ?>">Poništi</a><?php endif; ?>
		</form>
		<table class="widefat striped">
			<thead><tr><th style="width:56px">Foto</th><th>Handle</th><th>Ime</th><th>Email</th><?php if ( $levels ) : ?><th>Nivo</th><?php endif; ?><th>Muška lista</th><th>Ženska lista</th><th>Status</th><th>Napravljen</th><th>Akcije</th></tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="<?php echo $levels ? 10 : 9; ?>"><?php echo '' !== $search ? 'Nema profila za ovu pretragu.' : 'Još nema profila.'; ?></td></tr>
			<?php endif; ?>
			<?php $fan_lists = new FanLists(); foreach ( $rows as $row ) : $hidden = 'hidden' === $row['status']; $shadow = 'shadow' === $row['status']; ?>
				<tr>
					<td><img src="<?php echo esc_url( Avatars::url( (string) $row['avatar_path'] ) ); ?>" alt="" width="40" height="40" style="border-radius:50%;object-fit:cover"></td>
					<td><?php if ( $hidden ) : ?>@<?php echo esc_html( $row['handle'] ); ?><?php else : ?><a href="<?php echo esc_url( Profiles::url( (string) $row['handle'] ) ); ?>" target="_blank" rel="noopener">@<?php echo esc_html( $row['handle'] ); ?></a><?php endif; ?></td>
					<td><?php echo esc_html( $row['display_name'] ); ?><?php if ( '' !== (string) $row['bio'] ) : ?><br><span class="description"><?php echo esc_html( wp_html_excerpt( (string) $row['bio'], 120, '…' ) ); ?></span><?php endif; ?></td>
					<td><?php echo esc_html( (string) ( $row['user_email'] ?? '—' ) ); ?></td>
					<?php if ( $levels ) : $lv = Reputation::summary( (int) $row['user_id'], $row ); ?><td><?php echo (int) $lv['level']['level']; ?> · <?php echo esc_html( $lv['level']['name'] ); ?><br><span class="description"><?php echo (int) $lv['xp']; ?> XP</span></td><?php endif; ?>
					<?php foreach ( FanRanking::SCORING as $board ) : ?><td><?php self::standing_cell( $fan_lists->standing( (int) $row['user_id'], $board, $row ) ); ?></td><?php endforeach; ?>
					<td><?php echo $hidden ? '<strong>Skriven</strong>' : ( $shadow ? '<strong>Isključen iz rangiranja</strong>' : 'Aktivan' ); ?></td>
					<td><?php echo esc_html( mysql2date( 'Y-m-d', (string) $row['created_at'] ) ); ?></td>
					<td>
						<?php if ( $hidden || $shadow ) : self::action_button( (int) $row['user_id'], 'show', $hidden ? 'Prikaži' : 'Vrati u rangiranje' ); else : self::action_button( (int) $row['user_id'], 'hide', 'Sakrij' ); self::action_button( (int) $row['user_id'], 'shadow', 'Isključi iz rangiranja' ); endif; ?>
						<?php if ( '' !== (string) $row['avatar_path'] ) { self::action_button( (int) $row['user_id'], 'remove_avatar', 'Ukloni foto' ); } ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%', self::page_url( array( 's' => $search ) ) ), 'format' => '', 'current' => $paged, 'total' => $pages ) ) ) . '</div></div>';
		}
		self::render_fan_ranking();
		self::render_lists_without_profile();
		if ( $levels ) { self::render_reputation(); }
		echo '</div>';
	}

	/** The top of the men's and the women's fan ranking as they stand, with the lists behind each. */
	private static function render_fan_ranking(): void {
		global $wpdb;
		$ranking   = new FanRanking();
		$standings = $ranking->standings();
		$t         = Schema::tables();
		echo '<h2>Fan ranking</h2><p>Poene daje samo zvanični Top ' . (int) FanLists::OFFICIAL_SIZE . ' muške i ženske liste (mesta 31–' . (int) FanLists::SIZE . ' su proširena lista i ne boduju se). Lista se računa kada je vlasnik čitalac sa potvrđenim emailom, nalog je stariji od ' . (int) Config::fan_min_account_hours() . 'h, profil nije skriven ni isključen, i lista je sačuvana ili potvrđena u poslednjih ' . (int) FanLists::stale_days() . ' dana. Privatne liste (po kategorijama, koliko god čitalac želi) se ne boduju.</p>';
		$legacy = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['fan_lists']} WHERE board_key=%s", FanRanking::BOARD ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		if ( $legacy > 0 ) {
			echo '<div class="notice notice-warning inline"><p>Još <strong>' . (int) $legacy . '</strong> starih Top 10 lista čeka podelu na mušku i žensku listu. Dele se same pri sledećim posetama sajtu; dok se ne podele, ne računaju se.</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 8px"><input type="hidden" name="action" value="' . esc_attr( self::CONVERT_ACTION ) . '">';
			wp_nonce_field( self::CONVERT_ACTION );
			echo '<button class="button">Podeli stare liste sada</button></form></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 12px"><input type="hidden" name="action" value="' . esc_attr( self::RECHECK_ACTION ) . '">';
		wp_nonce_field( self::RECHECK_ACTION );
		echo '<button class="button">Proveri liste ponovo</button> <span class="description">Ponovo utvrđuje koje se liste računaju (uloga i potvrđen email). Potrebno samo za liste sačuvane pre izdanja 2.23.0; posle toga se status menja sam.</span></form>';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and fixed board keys.
		$private = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT l.id) FROM {$t['fan_lists']} l JOIN {$t['fan_list_items']} i ON i.list_id=l.id WHERE l.board_key NOT IN ('" . FanRanking::MALE . "','" . FanRanking::FEMALE . "','" . FanRanking::BOARD . "')" );
		echo '<p class="description">Privatnih lista sa bar jednim borcem: ' . (int) $private . '.</p>';
		echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:16px;max-width:1400px">';
		foreach ( array( FanRanking::MALE => 'Muškarci', FanRanking::FEMALE => 'Žene' ) as $board => $label ) {
			$standing = $standings[ $board ] ?? array( 'lists' => 0, 'waiting' => 0, 'stale' => 0, 'next_counts_at' => null, 'rows' => array() );
			$top      = array_slice( $standing['rows'], 0, 20 );
			$fighters = $ranking->fighters( array_column( $top, 'fighter_id' ), $board );
			echo '<div><h3>' . esc_html( $label ) . '</h3><p>Računa se <strong>' . (int) $standing['lists'] . '</strong> lista.';
			if ( $standing['waiting'] > 0 ) { echo ' Još ' . (int) $standing['waiting'] . ' čeka starost naloga; prva počinje da se računa ' . esc_html( self::when( (string) $standing['next_counts_at'] ) ) . '.'; }
			if ( $standing['stale'] > 0 ) { echo ' Zastarelih (ne računaju se): ' . (int) $standing['stale'] . '.'; }
			echo '</p><table class="widefat striped"><thead><tr><th>#</th><th>Borac</th><th>Poeni</th><th>Na listama</th><th>Prvo mesto</th></tr></thead><tbody>';
			if ( ! $top ) { echo '<tr><td colspan="5">Još nema lista koje se računaju.</td></tr>'; }
			foreach ( $top as $index => $row ) {
				$name = (string) ( $fighters[ $row['fighter_id'] ]['display_name'] ?? ( 'Borac #' . $row['fighter_id'] ) );
				echo '<tr><td>' . (int) ( $index + 1 ) . '</td><td>' . esc_html( $name ) . '</td><td>' . esc_html( FanRanking::format_points( (int) $row['points'] ) ) . '</td><td>' . (int) $row['picks'] . '</td><td>' . (int) $row['firsts'] . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</div>';
	}

	/**
	 * Lists kept by accounts without a profile: staff testing the editor, readers who skipped the profile. They never
	 * show in the profile table, so without this nobody can see why they are missing from the fan ranking.
	 */
	private static function render_lists_without_profile(): void {
		global $wpdb;
		$t = Schema::tables();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.user_id, l.board_key, l.updated_at, u.user_email FROM {$t['fan_lists']} l LEFT JOIN {$t['profiles']} p ON p.user_id=l.user_id LEFT JOIN {$wpdb->users} u ON u.ID=l.user_id WHERE l.board_key IN (%s,%s) AND p.id IS NULL ORDER BY l.updated_at DESC LIMIT 50", FanRanking::MALE, FanRanking::FEMALE ), ARRAY_A ) ?: array();
		if ( ! $rows ) { return; }
		$lists = new FanLists();
		echo '<h3>Liste naloga bez profila</h3><table class="widefat striped" style="max-width:960px"><thead><tr><th>Email</th><th>Lista</th><th>Računa se</th><th>Poslednja izmena</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( (string) ( $row['user_email'] ?? ( 'Nalog #' . (int) $row['user_id'] ) ) ) . '</td><td>' . esc_html( FanLists::label( (string) $row['board_key'] ) ) . '</td><td>';
			self::standing_cell( $lists->standing( (int) $row['user_id'], (string) $row['board_key'] ) );
			echo '</td><td>' . esc_html( mysql2date( 'Y-m-d H:i', (string) $row['updated_at'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** @param array{counts:bool,reason:string,from:?string} $standing */
	private static function standing_cell( array $standing ): void {
		$label = self::STANDING_LABELS[ $standing['reason'] ] ?? $standing['reason'];
		if ( in_array( $standing['reason'], array( 'waiting', 'stale' ), true ) && $standing['from'] ) { $label .= ' (od ' . self::when( $standing['from'] ) . ')'; }
		echo $standing['counts'] ? '<strong>' . esc_html( $label ) . '</strong>' : esc_html( $label );
	}

	private static function when( string $iso ): string {
		$time = strtotime( $iso );
		return false === $time ? '—' : wp_date( 'Y-m-d H:i', $time );
	}

	/** The account-age rule for the fan ranking and for props. */
	private static function render_settings(): void {
		$hours    = Config::fan_min_account_hours();
		$filtered = has_filter( 'mmaf_community_fan_min_account_hours' );
		echo '<h2>Fan liste</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::SETTINGS_ACTION ) . '">';
		wp_nonce_field( self::SETTINGS_ACTION );
		echo '<p><label for="mmafc-fan-hours"><strong>Starost naloga pre nego što se lista računa</strong></label><br><input type="number" id="mmafc-fan-hours" name="fan_min_account_hours" min="0" max="720" step="1" value="' . esc_attr( (string) $hours ) . '" style="width:6em"> sati ';
		submit_button( 'Sačuvaj', 'secondary', 'submit', false );
		echo '</p><p class="description">Isto pravilo važi i za davanje props. Štiti fan ranking od serije svežih naloga; podrazumevano 24. Na stagingu se može staviti 0 radi testiranja.' . ( $filtered ? ' <strong>Pažnja:</strong> filter <code>mmaf_community_fan_min_account_hours</code> menja ovu vrednost u kodu.' : '' ) . '</p></form>';
	}

	public static function save_settings(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
		check_admin_referer( self::SETTINGS_ACTION );
		Config::save_fan_min_account_hours( (int) wp_unslash( $_POST['fan_min_account_hours'] ?? 24 ) );
		FanRanking::changed();
		wp_safe_redirect( self::page_url( array( 'mmafc_done' => 1 ) ) );
		exit;
	}

	/** Split the remaining mixed lists of earlier releases now, instead of waiting for visits to do it. */
	public static function convert(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
		check_admin_referer( self::CONVERT_ACTION );
		$left = ( new FanLists() )->convert_legacy( 1000 );
		if ( 0 === $left ) { update_option( FanLists::LAYOUT_OPTION, FanLists::LAYOUT, true ); }
		wp_safe_redirect( self::page_url( array( 'mmafc_converted' => $left ) ) );
		exit;
	}

	public static function recheck(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
		check_admin_referer( self::RECHECK_ACTION );
		$changed = ( new FanLists() )->restamp_all();
		wp_safe_redirect( self::page_url( array( 'mmafc_rechecked' => $changed ) ) );
		exit;
	}

	/** Who has the most XP, and who gave the most props lately: the place a ring of accounts rating each other shows up. */
	private static function render_reputation(): void {
		global $wpdb;
		$t = Schema::tables();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$leaders = $wpdb->get_results( "SELECT p.user_id, p.handle, p.status, p.rep_points, (SELECT COUNT(*) FROM {$t['ratings']} r WHERE r.owner_user_id=p.user_id) AS received FROM {$t['profiles']} p ORDER BY p.rep_points DESC, p.id ASC LIMIT 20", ARRAY_A ) ?: array();
		$raters  = $wpdb->get_results( $wpdb->prepare( "SELECT r.rater_user_id, p.handle, p.status, COUNT(*) AS given, SUM(r.value=3) AS elite, COUNT(DISTINCT r.owner_user_id) AS owners FROM {$t['ratings']} r LEFT JOIN {$t['profiles']} p ON p.user_id=r.rater_user_id WHERE r.updated_at>=%s GROUP BY r.rater_user_id, p.handle, p.status ORDER BY given DESC LIMIT 20", gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ), ARRAY_A ) ?: array();
		// phpcs:enable
		echo '<h2>Kredibilitet</h2><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:16px;max-width:1400px">';
		echo '<div><h3>Najviše XP</h3><table class="widefat striped"><thead><tr><th>Handle</th><th>Nivo</th><th>XP</th><th>Primljeni props</th></tr></thead><tbody>';
		if ( ! $leaders ) { echo '<tr><td colspan="4">Još nema profila.</td></tr>'; }
		foreach ( $leaders as $row ) {
			$lv = Reputation::summary( (int) $row['user_id'], $row );
			echo '<tr><td>@' . esc_html( (string) $row['handle'] ) . ( 'active' !== $row['status'] ? ' <span class="description">(' . esc_html( (string) $row['status'] ) . ')</span>' : '' ) . '</td><td>' . (int) $lv['level']['level'] . ' · ' . esc_html( $lv['level']['name'] ) . '</td><td>' . (int) $lv['xp'] . '</td><td>' . (int) $row['received'] . '</td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<div><h3>Najviše datih props, poslednjih 7 dana</h3><table class="widefat striped"><thead><tr><th>Handle</th><th>Dato</th><th>Od toga Elite</th><th>Različitih lista</th></tr></thead><tbody>';
		if ( ! $raters ) { echo '<tr><td colspan="4">Nema props u poslednjih 7 dana.</td></tr>'; }
		foreach ( $raters as $row ) {
			echo '<tr><td>' . ( null !== $row['handle'] ? '@' . esc_html( (string) $row['handle'] ) : 'Nalog #' . (int) $row['rater_user_id'] ) . ( null !== $row['status'] && 'active' !== $row['status'] ? ' <span class="description">(' . esc_html( (string) $row['status'] ) . ')</span>' : '' ) . '</td><td>' . (int) $row['given'] . '</td><td>' . (int) $row['elite'] . '</td><td>' . (int) $row['owners'] . '</td></tr>';
		}
		echo '</tbody></table><p class="description">Mnogo Elite ocena malom broju lista može značiti dogovor naloga. Takav nalog isključite iz rangiranja: profil ostaje, a njegove ocene i liste prestaju da se računaju.</p></div></div>';
	}

	/** Every profile as CSV, for Excel; cells a spreadsheet would run as a formula are neutralised. */
	public static function export(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
		check_admin_referer( self::EXPORT_ACTION );
		global $wpdb;
		$t      = Schema::tables();
		$levels = Config::reputation_schema_ready();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows   = $wpdb->get_results( "SELECT p.*, u.user_email FROM {$t['profiles']} p LEFT JOIN {$wpdb->users} u ON u.ID=p.user_id ORDER BY p.created_at, p.id", ARRAY_A ) ?: array();
		$out    = array();
		foreach ( $rows as $row ) {
			$line = array( '@' . $row['handle'], $row['display_name'], (string) ( $row['user_email'] ?? '' ), $row['status'], '' !== (string) $row['avatar_path'] ? 'da' : 'ne', '' !== (string) $row['bio'] ? 'da' : 'ne', mysql2date( 'Y-m-d', (string) $row['created_at'] ) );
			if ( $levels ) { $lv = Reputation::summary( (int) $row['user_id'], $row ); $line[] = $lv['level']['level'] . ' ' . $lv['level']['name']; $line[] = $lv['xp']; }
			$out[] = $line;
		}
		$headers = array( 'Handle', 'Ime', 'Email', 'Status', 'Foto', 'Biografija', 'Napravljen' );
		if ( $levels ) { $headers[] = 'Nivo'; $headers[] = 'XP'; }
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="mma-future-profili-' . gmdate( 'Y-m-d' ) . '.csv"' );
		echo FollowersReport::csv( $headers, $out ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV, not HTML.
		exit;
	}

	/**
	 * The switches below do nothing while the feature itself is off, so say exactly what keeps it off and how to fix it.
	 */
	private static function render_disabled(): void {
		$texts = array(
			'schema'           => 'Baza još nije migrirana na šemu ' . esc_html( Config::SCHEMA_VERSION ) . '.',
			'constant_missing' => 'Konstanta <code>MMAF_COMMUNITY_ENABLED</code> nije definisana u <code>wp-config.php</code>.',
			'constant_value'   => 'Konstanta <code>MMAF_COMMUNITY_ENABLED</code> postoji, ali ima vrednost <code>' . esc_html( defined( 'MMAF_COMMUNITY_ENABLED' ) ? var_export( MMAF_COMMUNITY_ENABLED, true ) : '' ) . '</code>. Mora biti <code>true</code>, bez navodnika.', // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			'accounts'         => 'Nalozi čitalaca su isključeni: zajednica traži i <code>MMAF_NOTIFICATIONS_ENABLED</code> = <code>true</code>.',
			'filter'           => 'Isključuje je filter <code>mmaf_community_feature_enabled</code> (kod u nekom pluginu ili temi).',
		);
		echo '<div class="notice notice-warning"><p><strong>Zajednica je isključena, pa čitaoci ne vide ništa od nje</strong> (profil, fan liste, nivoi). Prekidači oblasti ispod počinju da važe tek kada se ovo reši:</p><ul style="list-style:disc;margin-left:20px">';
		foreach ( Config::disabled_reasons() as $reason ) { echo '<li>' . ( $texts[ $reason ] ?? esc_html( $reason ) ) . '</li>'; } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup, dynamic parts escaped above.
		echo '</ul>';
		if ( array_intersect( array( 'constant_missing', 'constant_value' ), Config::disabled_reasons() ) ) {
			echo '<p>U <code>wp-config.php</code> dodajte ovu liniju <strong>iznad</strong> reda <code>/* That\'s all, stop editing! */</code> (linija ispod njega se učitava prekasno):</p><pre style="background:#f6f7f7;padding:8px 12px;display:inline-block">define( \'MMAF_COMMUNITY_ENABLED\', true );</pre>';
		}
		echo '</div>';
	}

	/** One checkbox per area. Saved to the `mmaf_community_areas` option, which the `mmaf_community_area_enabled` filter can still override. */
	private static function render_areas(): void {
		$on = Config::areas();
		echo '<h2>Oblasti</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::AREAS_ACTION ) . '">';
		wp_nonce_field( self::AREAS_ACTION );
		echo '<fieldset><legend class="screen-reader-text">Uključene oblasti</legend>';
		foreach ( Config::AREAS as $area ) {
			$label = self::AREA_LABELS[ $area ] ?? array( $area, '' );
			echo '<p><label><input type="checkbox" name="areas[]" value="' . esc_attr( $area ) . '"' . checked( in_array( $area, $on, true ), true, false ) . '> <strong>' . esc_html( $label[0] ) . '</strong></label>' . ( '' !== $label[1] ? ' <span class="description">' . esc_html( $label[1] ) . '</span>' : '' ) . '</p>';
		}
		echo '</fieldset>';
		submit_button( 'Sačuvaj oblasti', 'secondary', 'submit', false );
		echo '</form>';
	}

	public static function save_areas(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
		check_admin_referer( self::AREAS_ACTION );
		$picked = array_map( 'sanitize_key', (array) wp_unslash( $_POST['areas'] ?? array() ) );
		Config::save_areas( $picked );
		wp_safe_redirect( self::page_url( array( 'mmafc_done' => 1 ) ) );
		exit;
	}

	public static function moderate(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
		check_admin_referer( self::ACTION );
		$user_id  = absint( $_POST['user_id'] ?? 0 );
		$task     = sanitize_key( $_POST['task'] ?? '' );
		$profiles = new Profiles();
		if ( $user_id && Config::schema_ready() && $profiles->find_by_user( $user_id ) ) {
			if ( 'hide' === $task ) { $profiles->set_status( $user_id, 'hidden' ); }
			elseif ( 'show' === $task ) { $profiles->set_status( $user_id, 'active' ); }
			elseif ( 'shadow' === $task ) { $profiles->set_status( $user_id, 'shadow' ); }
			elseif ( 'remove_avatar' === $task ) { Avatars::delete( $profiles->set_avatar( $user_id, '' ) ); }
		}
		wp_safe_redirect( self::page_url( array( 'mmafc_done' => 1 ) ) );
		exit;
	}

	private static function action_button( int $user_id, string $task, string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 4px 4px 0">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="task" value="' . esc_attr( $task ) . '"><input type="hidden" name="user_id" value="' . esc_attr( (string) $user_id ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<button class="button button-small">' . esc_html( $label ) . '</button></form>';
	}

	private static function page_url( array $args = array() ): string {
		return add_query_arg( array_filter( array( 'page' => self::PAGE_SLUG ) + $args, static fn( $value ) => '' !== $value && null !== $value ), admin_url( 'admin.php' ) );
	}
}
