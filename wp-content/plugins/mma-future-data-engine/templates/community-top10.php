<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

use MMAF\DataEngine\Services\Community\FanBoard;
use MMAF\DataEngine\Services\Community\FanLists;
use MMAF\DataEngine\Services\Community\FanRanking;
use MMAF\DataEngine\Services\Community\Module;

// Template-scope variables are WordPress globals here. Never use names such as $page, $s or $post: get_header() resets them.
// The lists themselves are loaded by the script: they change as the reader works, and a draft may be waiting in the browser.
$mmafc_divisions = array();
foreach ( FanLists::DIVISIONS as $mmafc_division ) { $mmafc_divisions[ $mmafc_division ] = FanLists::label( $mmafc_division ); }
status_header( 200 );
get_header();
?>
<main id="primary" class="mmafc-page">
	<div class="mmafc-shell">
		<?php Module::account_nav( 'top-10' ); ?>
		<header class="mmafc-head">
			<h1>My rankings</h1>
			<p>Rank up to <?php echo (int) FanLists::SIZE; ?> men and <?php echo (int) FanLists::SIZE; ?> women. Every fighter on those two lists earns points in the <a class="mmafc-link" href="<?php echo esc_url( FanBoard::url( true ) ); ?>">fan ranking</a>: the higher you place them, the more they get. Lists for single divisions are private, just for you.</p>
		</header>

		<div class="mmafc-card mmafc-editor" data-mmafc-editor data-size="<?php echo (int) FanLists::SIZE; ?>">
			<nav class="mmafc-lists" aria-label="Your lists">
				<div class="mmafc-filter" data-mmafc-boards>
					<button type="button" class="mmafc-filter__link" data-mmafc-board="<?php echo esc_attr( FanRanking::MALE ); ?>">Men’s Top <?php echo (int) FanLists::SIZE; ?> <span class="mmafc-lists__count" data-mmafc-board-count></span></button>
					<button type="button" class="mmafc-filter__link" data-mmafc-board="<?php echo esc_attr( FanRanking::FEMALE ); ?>">Women’s Top <?php echo (int) FanLists::SIZE; ?> <span class="mmafc-lists__count" data-mmafc-board-count></span></button>
				</div>
				<label class="mmafc-lists__private">
					<span class="mmafc-lists__label">Private division list</span>
					<select class="mmafc-input mmafc-lists__select" data-mmafc-board-select>
						<option value="">Choose a division</option>
						<?php foreach ( $mmafc_divisions as $mmafc_key => $mmafc_label ) : ?>
							<option value="<?php echo esc_attr( $mmafc_key ); ?>"><?php echo esc_html( $mmafc_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</nav>

			<p class="mmafc-note" data-mmafc-editor-note hidden></p>
			<div class="mmafc-note mmafc-note--warning mmafc-stale" data-mmafc-stale hidden>
				<p class="mmafc-stale__text" data-mmafc-stale-text></p>
				<button type="button" class="mmafc-button mmafc-button--secondary" data-mmafc-confirm>My list is still current</button>
			</div>

			<section class="mmafc-editor__zone" aria-labelledby="mmafc-picks-title">
				<div class="mmafc-editor__head">
					<h2 class="mmafc-editor__title" id="mmafc-picks-title" data-mmafc-list-title>Men’s Top <?php echo (int) FanLists::SIZE; ?></h2>
					<p class="mmafc-editor__total" data-mmafc-total></p>
				</div>
				<ol class="mmafc-rows mmafc-rows--picks" data-mmafc-picks aria-describedby="mmafc-picks-help"></ol>
				<p class="mmafc-hint" id="mmafc-picks-help">Drag a fighter by the handle, or use the arrows. With a keyboard, focus a handle and press the up and down arrow keys; Page Up and Page Down move ten places, Home and End to the top or the bottom.</p>
				<div class="mmafc-fill" data-mmafc-fill hidden>
					<span class="mmafc-fill__label" data-mmafc-fill-label>Start from the official order:</span>
					<?php foreach ( array( 10, 30, 50, 100 ) as $mmafc_n ) : ?>
						<button type="button" class="mmafc-button mmafc-button--secondary mmafc-button--small" data-mmafc-fill-to="<?php echo (int) $mmafc_n; ?>">Top <?php echo (int) $mmafc_n; ?></button>
					<?php endforeach; ?>
				</div>
			</section>

			<section class="mmafc-editor__zone mmafc-editor__zone--field" data-mmafc-field-zone aria-labelledby="mmafc-field-title">
				<div class="mmafc-editor__head">
					<h2 class="mmafc-editor__title" id="mmafc-field-title">The field</h2>
					<label class="mmafc-visually-hidden" for="mmafc-field-search">Search fighters</label>
					<input class="mmafc-input mmafc-input--search" id="mmafc-field-search" type="search" placeholder="Search fighters" autocomplete="off" data-mmafc-field-search>
				</div>
				<p class="mmafc-hint" data-mmafc-field-hint>Every ranked fighter who can go on this list, in official order. Add a fighter or drag them up into your list.</p>
				<ul class="mmafc-rows mmafc-rows--field" data-mmafc-field></ul>
				<p class="mmafc-status" data-mmafc-field-status role="status" aria-live="polite"></p>
				<button type="button" class="mmafc-button mmafc-button--secondary" data-mmafc-field-more hidden>Show more fighters</button>
			</section>

			<p class="mmafc-visually-hidden" data-mmafc-live aria-live="assertive"></p>

			<div class="mmafc-share" data-mmafc-share hidden>
				<p class="mmafc-share__title" data-mmafc-share-title>Your list is saved.</p>
				<p class="mmafc-share__text" data-mmafc-share-text></p>
				<div class="mmafc-share__actions">
					<a class="mmafc-button mmafc-button--secondary" data-mmafc-share-link href="">View your profile</a>
					<button type="button" class="mmafc-button mmafc-button--quiet" data-mmafc-share-copy hidden>Copy link</button>
				</div>
				<p class="mmafc-status" data-mmafc-share-status role="status" aria-live="polite"></p>
			</div>

			<section class="mmafc-poster" data-mmafc-poster aria-labelledby="mmafc-poster-title" hidden>
				<div class="mmafc-editor__head">
					<h2 class="mmafc-editor__title" id="mmafc-poster-title">Share as an image</h2>
				</div>
				<p class="mmafc-hint">A picture of your saved list to post or send, marked as your personal fan ranking with the date it was made.</p>
				<fieldset class="mmafc-poster__sizes">
					<legend class="mmafc-visually-hidden">How many fighters</legend>
					<?php foreach ( array( '10' => 'Top 10', '30' => 'Top 30', '50' => 'Top 50', 'all' => 'Whole list' ) as $mmafc_value => $mmafc_label ) : ?>
						<label class="mmafc-poster__size"><input type="radio" name="mmafc-poster-size" value="<?php echo esc_attr( $mmafc_value ); ?>" data-mmafc-poster-size<?php checked( '10', $mmafc_value ); ?>> <span data-mmafc-poster-size-label><?php echo esc_html( $mmafc_label ); ?></span></label>
					<?php endforeach; ?>
				</fieldset>
				<div class="mmafc-poster__actions">
					<button type="button" class="mmafc-button" data-mmafc-poster-make>Create image</button>
					<button type="button" class="mmafc-button mmafc-button--secondary" data-mmafc-poster-png hidden>Download PNG</button>
					<button type="button" class="mmafc-button mmafc-button--secondary" data-mmafc-poster-jpg hidden>Download JPG</button>
					<button type="button" class="mmafc-button mmafc-button--quiet" data-mmafc-poster-share hidden>Share</button>
				</div>
				<p class="mmafc-status" data-mmafc-poster-status role="status" aria-live="polite"></p>
				<div class="mmafc-poster__preview" data-mmafc-poster-preview></div>
			</section>

			<div class="mmafc-savebar">
				<p class="mmafc-savebar__status" data-mmafc-save-status role="status" aria-live="polite"></p>
				<button type="button" class="mmafc-button mmafc-button--quiet" data-mmafc-reset hidden>Reset</button>
				<button type="button" class="mmafc-button" data-mmafc-save>Save list</button>
			</div>
		</div>
		<noscript><p class="mmafc-note mmafc-note--warning">Building your rankings needs JavaScript.</p></noscript>
	</div>
</main>
<?php
get_footer();
