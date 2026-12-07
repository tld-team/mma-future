<?php
namespace MMAF\DataEngine\Admin;

use MMAF\DataEngine\Services\System\SystemCheckService;
use MMAF\DataEngine\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SystemCheckPage {
	public static function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'mma-future-data-engine' ) );
		}

		$service = new SystemCheckService();
		$result  = null;
		$notice  = null;

		if ( isset( $_POST['mmaf_run_system_check'] ) ) {
			check_admin_referer( 'mmaf_run_system_check' );
			$result = $service->run();
			$notice = __( 'Backend system check completed.', 'mma-future-data-engine' );
		}

		if ( null === $result ) {
			$result = $service->latest();
		}

		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'MMA Future System Check', 'mma-future-data-engine' ); ?></h1>

			<?php if ( $notice ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html( $notice ); ?></p>
				</div>
			<?php endif; ?>

			<p><?php echo esc_html__( 'Run a read-only backend integrity check before handoff, deployment, or major follow-up work.', 'mma-future-data-engine' ); ?></p>

			<form method="post">
				<?php wp_nonce_field( 'mmaf_run_system_check' ); ?>
				<?php if ( function_exists( 'submit_button' ) ) : ?>
					<?php submit_button( __( 'Run System Check', 'mma-future-data-engine' ), 'primary', 'mmaf_run_system_check' ); ?>
				<?php else : ?>
					<p class="submit">
						<input type="submit" name="mmaf_run_system_check" class="button button-primary" value="<?php echo esc_attr__( 'Run System Check', 'mma-future-data-engine' ); ?>">
					</p>
				<?php endif; ?>
			</form>

			<?php self::render_coverage(); ?>

			<?php if ( ! $result ) : ?>
				<p><?php echo esc_html__( 'No backend system check has been run yet.', 'mma-future-data-engine' ); ?></p>
			<?php else : ?>
				<?php self::render_summary( $result ); ?>
				<?php self::render_checks( $result ); ?>
				<?php self::render_report( $result ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_coverage(): void {
		$gaps = new \MMAF\DataEngine\Services\Operations\CoverageGaps();
		$from = \MMAF\DataEngine\Services\Operations\CoverageGaps::default_from();
		$rows = $gaps->career_only( $from );
		$url  = static fn( string $kind ): string => wp_nonce_url( admin_url( 'admin-post.php?action=mmaf_coverage_gaps_export&kind=' . $kind ), 'mmaf_coverage_gaps_export' );
		?>
		<h2>Pokrivenost događaja od <?php echo esc_html( $from ); ?></h2>
		<p>Borci stižu samo kroz skinute kartone događaja. <strong><?php echo (int) count( $rows ); ?></strong> događaja u periodu postoji samo zato što se pominju u karijeri nekog borca — njihov karton nikad nije skinut, pa ostali učesnici fale. UFC, Road to UFC i Contender Series se ne računaju.</p>
		<p>
			<a class="button button-primary" href="<?php echo esc_url( $url( 'urls' ) ); ?>">Spisak za scraper (URL-ovi, uključuje i događaje iz sačuvanih profila)</a>
			<a class="button" href="<?php echo esc_url( $url( 'known' ) ); ?>">Događaji koje sajt već ima (za dopunu listinga)</a>
			<a class="button" href="<?php echo esc_url( $url( 'json' ) ); ?>">Pun izveštaj (JSON, sa kontrolnom listom)</a>
		</p>
		<p>Profili koje ranking duguje: sačuvan profil stariji od <?php echo (int) \MMAF\DataEngine\Services\DataPipeline\StaleCandidates::MIN_AGE_DAYS; ?> dana (i za rangirane, da ne ispadnu posle 30 dana) i borci sa skinutog kartona iz perioda koji nemaju profil. Redom: rangirani, čeka odobrenje, odobreni, bez profila, ostali. Sačuvaj u <code>data/latest/</code>; <code>prepare_fighters.py</code> ga dodaje iza novih boraca iz događaja.
			<a class="button" href="<?php echo esc_url( $url( 'stale' ) ); ?>">Red za osvežavanje (source_enrichment_queue.json)</a></p>
		<?php if ( $rows ) : ?>
			<details><summary>Najnovijih <?php echo (int) min( 30, count( $rows ) ); ?></summary><table class="widefat striped"><tbody>
			<?php foreach ( array_slice( $rows, 0, 30 ) as $row ) : ?>
				<tr><td><?php echo esc_html( $row['event_date'] ); ?></td><td><?php echo esc_html( $row['event_name'] ); ?></td><td><?php echo (int) $row['known_bouts']; ?> poznatih borbi</td><td><?php if ( $row['event_url'] ) : ?><a href="<?php echo esc_url( $row['event_url'] ); ?>" target="_blank" rel="noopener noreferrer">Tapology</a><?php endif; ?></td></tr>
			<?php endforeach; ?>
			</tbody></table></details>
		<?php endif;
	}

	public static function handle_coverage_export(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) { wp_die( 'Forbidden', 403 ); }
		check_admin_referer( 'mmaf_coverage_gaps_export' );
		if ( function_exists( 'set_time_limit' ) ) { @set_time_limit( 300 ); }
		$kind = sanitize_key( wp_unslash( $_GET['kind'] ?? 'urls' ) );
		$gaps = new \MMAF\DataEngine\Services\Operations\CoverageGaps();
		$from = \MMAF\DataEngine\Services\Operations\CoverageGaps::default_from();
		$stamp = gmdate( 'Ymd-His' );
		if ( 'stale' === $kind ) {
			$body = wp_json_encode( ( new \MMAF\DataEngine\Services\DataPipeline\StaleCandidates() )->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); $name = 'source_enrichment_queue.json'; $type = 'application/json';
		} elseif ( 'known' === $kind ) {
			$body = implode( "\n", $gaps->known( $from ) ) . "\n"; $name = "known-events-$stamp.txt"; $type = 'text/plain';
		} elseif ( 'json' === $kind ) {
			$body = wp_json_encode( $gaps->report( $from ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); $name = "coverage-gaps-$stamp.json"; $type = 'application/json';
		} else {
			$lines = array( '# Events since ' . $from . ' without a scraped results card; use with --force-recheck-event-file' );
			foreach ( $gaps->report( $from )['events'] as $event ) { if ( ! empty( $event['event_url'] ) ) { $lines[] = $event['event_url'] . '  # ' . $event['event_date'] . ' ' . $event['event_name']; } }
			$body = implode( "\n", $lines ) . "\n"; $name = "coverage-gaps-$stamp.txt"; $type = 'text/plain';
		}
		nocache_headers();
		header( 'Content-Type: ' . $type . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- plain-text download.
		exit;
	}

	private static function render_summary( array $result ): void {
		$summary = is_array( $result['summary'] ?? null ) ? $result['summary'] : array();
		$status  = (string) ( $result['status'] ?? 'unknown' );
		?>
		<h2><?php echo esc_html__( 'Latest Summary', 'mma-future-data-engine' ); ?></h2>
		<table class="widefat striped" style="max-width: 760px;">
			<tbody>
				<tr>
					<th scope="row"><?php echo esc_html__( 'Checked at', 'mma-future-data-engine' ); ?></th>
					<td><?php echo esc_html( (string) ( $result['checked_at'] ?? '' ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html__( 'Status', 'mma-future-data-engine' ); ?></th>
					<td><strong><?php echo esc_html( strtoupper( $status ) ); ?></strong></td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html__( 'Critical failures', 'mma-future-data-engine' ); ?></th>
					<td><?php echo esc_html( (string) ( $summary['critical_failures'] ?? 0 ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html__( 'Warnings', 'mma-future-data-engine' ); ?></th>
					<td><?php echo esc_html( (string) ( $summary['warnings'] ?? 0 ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html__( 'Tables checked', 'mma-future-data-engine' ); ?></th>
					<td><?php echo esc_html( (string) ( $summary['tables_checked'] ?? 0 ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html__( 'Integrity checks', 'mma-future-data-engine' ); ?></th>
					<td><?php echo esc_html( (string) ( $summary['integrity_checks'] ?? 0 ) ); ?></td>
				</tr>
			</tbody>
		</table>
		<?php
	}

	private static function render_checks( array $result ): void {
		$checks = is_array( $result['checks'] ?? null ) ? $result['checks'] : array();
		?>
		<h2><?php echo esc_html__( 'Checks', 'mma-future-data-engine' ); ?></h2>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php echo esc_html__( 'Status', 'mma-future-data-engine' ); ?></th>
					<th scope="col"><?php echo esc_html__( 'Check', 'mma-future-data-engine' ); ?></th>
					<th scope="col"><?php echo esc_html__( 'Value', 'mma-future-data-engine' ); ?></th>
					<th scope="col"><?php echo esc_html__( 'Expected', 'mma-future-data-engine' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $checks as $check ) : ?>
					<tr>
						<td><strong><?php echo esc_html( strtoupper( (string) ( $check['status'] ?? '' ) ) ); ?></strong></td>
						<td>
							<?php echo esc_html( (string) ( $check['label'] ?? '' ) ); ?><br>
							<code><?php echo esc_html( (string) ( $check['key'] ?? '' ) ); ?></code>
						</td>
						<td><?php echo esc_html( self::string_value( $check['value'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $check['expected'] ?? '' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_report( array $result ): void {
		?>
		<h2><?php echo esc_html__( 'Copyable Report', 'mma-future-data-engine' ); ?></h2>
		<textarea class="large-text code" rows="18" readonly><?php echo esc_textarea( wp_json_encode( $result, JSON_PRETTY_PRINT ) ); ?></textarea>
		<?php
	}

	private static function string_value( $value ): string {
		if ( null === $value ) {
			return '';
		}

		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		return (string) $value;
	}
}
