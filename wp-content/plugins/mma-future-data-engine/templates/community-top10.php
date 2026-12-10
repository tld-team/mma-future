<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

use MMAF\DataEngine\Services\Community\FanBoard;
use MMAF\DataEngine\Services\Community\FanLists;
use MMAF\DataEngine\Services\Community\FanRanking;
use MMAF\DataEngine\Services\Community\Module;

// Template-scope variables are WordPress globals here. Never use names such as $page, $s or $post: get_header() resets them.
// The lists themselves are loaded by the script: they change as the reader works, and a draft may be waiting in the browser.
$mmafc_official   = (int) FanLists::OFFICIAL_SIZE;
$mmafc_categories = array();
foreach ( FanLists::categories() as $mmafc_category ) { $mmafc_categories[ $mmafc_category ] = FanLists::category_label( $mmafc_category ); }
status_header( 200 );
get_header();
?>
<main id="primary" class="mmafc-page">
	<div class="mmafc-shell">
		<?php Module::account_nav( 'top-10' ); ?>
		<header class="mmafc-head">
			<h1>My rankings</h1>
			<p>You have two official lists: a men’s and a women’s Top <?php echo $mmafc_official; ?>. Every fighter in those <?php echo $mmafc_official; ?> places earns points in the <a class="mmafc-link" href="<?php echo esc_url( FanBoard::url( true ) ); ?>">fan ranking</a>: the higher you place them, the more they get. You can rank on down to <?php echo (int) FanLists::SIZE; ?>, and keep as many private lists as you like.</p>
		</header>

		<div class="mmafc-card mmafc-editor" data-mmafc-editor data-size="<?php echo (int) FanLists::SIZE; ?>" data-official-size="<?php echo $mmafc_official; ?>">
			<nav class="mmafc-lists" aria-label="Your lists">
				<div class="mmafc-lists__group">
					<p class="mmafc-lists__label">Official lists <span class="mmafc-lists__sub">Shown on your profile</span></p>
					<div class="mmafc-filter" data-mmafc-boards>
						<button type="button" class="mmafc-filter__link" data-mmafc-board="<?php echo esc_attr( FanRanking::MALE ); ?>">Men’s Top <?php echo $mmafc_official; ?> <span class="mmafc-lists__count" data-mmafc-board-count></span></button>
						<button type="button" class="mmafc-filter__link" data-mmafc-board="<?php echo esc_attr( FanRanking::FEMALE ); ?>">Women’s Top <?php echo $mmafc_official; ?> <span class="mmafc-lists__count" data-mmafc-board-count></span></button>
					</div>
				</div>
				<div class="mmafc-lists__group mmafc-lists__group--private">
					<p class="mmafc-lists__label">Private lists <span class="mmafc-lists__sub">Only you see them, and they earn no points</span></p>
					<div class="mmafc-lists__row">
						<div class="mmafc-filter" data-mmafc-private-lists></div>
						<p class="mmafc-hint" data-mmafc-private-empty>None yet.</p>
						<button type="button" class="mmafc-button mmafc-button--secondary mmafc-button--small" data-mmafc-new-open aria-controls="mmafc-new-list" aria-expanded="false">New private list</button>
					</div>
					<form class="mmafc-newlist" id="mmafc-new-list" data-mmafc-new hidden>
						<label class="mmafc-newlist__field">
							<span class="mmafc-sublabel">Fighters from</span>
							<select class="mmafc-input" data-mmafc-new-category>
								<?php foreach ( $mmafc_categories as $mmafc_key => $mmafc_label ) : ?>
									<option value="<?php echo esc_attr( $mmafc_key ); ?>"><?php echo esc_html( $mmafc_label ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label class="mmafc-newlist__field">
							<span class="mmafc-sublabel">Name (optional)</span>
							<input class="mmafc-input" type="text" maxlength="<?php echo (int) FanLists::NAME_MAX; ?>" autocomplete="off" placeholder="e.g. Prospects to watch" data-mmafc-new-name>
						</label>
						<button type="submit" class="mmafc-button" data-mmafc-new-create>Create list</button>
						<button type="button" class="mmafc-button mmafc-button--quiet" data-mmafc-new-cancel>Cancel</button>
						<p class="mmafc-status" data-mmafc-new-status role="status" aria-live="polite"></p>
					</form>
				</div>
			</nav>

			<p class="mmafc-note" data-mmafc-editor-note hidden></p>
			<div class="mmafc-note mmafc-note--warning mmafc-stale" data-mmafc-stale hidden>
				<p class="mmafc-stale__text" data-mmafc-stale-text></p>
				<button type="button" class="mmafc-button mmafc-button--secondary" data-mmafc-confirm>My list is still current</button>
			</div>

			<section class="mmafc-editor__zone" aria-labelledby="mmafc-picks-title">
				<div class="mmafc-editor__head mmafc-listhead">
					<div class="mmafc-listhead__text">
						<h2 class="mmafc-editor__title" id="mmafc-picks-title"><span data-mmafc-list-title>Men’s Top <?php echo $mmafc_official; ?></span> <span class="mmafc-tag mmafc-tag--official" data-mmafc-official-tag>Official</span><span class="mmafc-tag" data-mmafc-private-tag hidden>Private</span></h2>
						<p class="mmafc-editor__total" data-mmafc-total></p>
					</div>
					<?php // The mark is the poster in miniature: the button shows what it makes. ?>
					<button type="button" class="mmafc-sharetile" data-mmafc-poster-open aria-controls="mmafc-poster" aria-expanded="false" hidden>
						<span class="mmafc-sharetile__poster" aria-hidden="true"><i></i><i></i><i></i></span>
						<span class="mmafc-sharetile__body">
							<span class="mmafc-sharetile__label">Create your poster</span>
							<span class="mmafc-sharetile__hint" data-mmafc-poster-open-hint>Your ranking, ready to post anywhere</span>
						</span>
					</button>
				</div>
				<?php // Opens right under the title, so the picture is made where it was asked for, not below a list of a hundred rows. ?>
				<section class="mmafc-poster" id="mmafc-poster" data-mmafc-poster aria-labelledby="mmafc-poster-title" hidden>
					<div class="mmafc-poster__head">
						<div>
							<h3 class="mmafc-editor__title" id="mmafc-poster-title">Your ranking as a poster</h3>
							<p class="mmafc-hint">Turn your saved list into a poster with your name on it. Post it to Instagram, X or a group chat, or keep it for yourself.</p>
						</div>
						<button type="button" class="mmafc-iconbtn" data-mmafc-poster-close aria-label="Close"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
					</div>
					<div class="mmafc-poster__main">
						<div class="mmafc-poster__controls">
							<fieldset class="mmafc-poster__sizes">
								<legend class="mmafc-sublabel">How many fighters</legend>
								<?php foreach ( array( '10' => 'Top 10', (string) $mmafc_official => 'Top ' . $mmafc_official, '50' => 'Top 50', 'all' => 'Whole list' ) as $mmafc_value => $mmafc_label ) : ?>
									<label class="mmafc-poster__size"><input type="radio" name="mmafc-poster-size" value="<?php echo esc_attr( $mmafc_value ); ?>" data-mmafc-poster-size<?php checked( '10', $mmafc_value ); ?>> <span data-mmafc-poster-size-label><?php echo esc_html( $mmafc_label ); ?></span></label>
								<?php endforeach; ?>
							</fieldset>
							<div class="mmafc-poster__actions">
								<button type="button" class="mmafc-button" data-mmafc-poster-make>Create poster</button>
								<button type="button" class="mmafc-button mmafc-button--secondary" data-mmafc-poster-png hidden>Download PNG</button>
								<button type="button" class="mmafc-button mmafc-button--secondary" data-mmafc-poster-jpg hidden>Download JPG</button>
								<button type="button" class="mmafc-button mmafc-button--quiet" data-mmafc-poster-share hidden>Share</button>
							</div>
							<p class="mmafc-status" data-mmafc-poster-status role="status" aria-live="polite"></p>
						</div>
						<div class="mmafc-poster__preview" data-mmafc-poster-preview></div>
					</div>
				</section>
				<p class="mmafc-rule" data-mmafc-official-rule><strong>Only places 1–<?php echo $mmafc_official; ?> count toward the fan ranking.</strong> You can keep ranking down to <?php echo (int) FanLists::SIZE; ?>: places <?php echo $mmafc_official + 1; ?>–<?php echo (int) FanLists::SIZE; ?> are your extended list and earn no points.</p>
				<div class="mmafc-listtools" data-mmafc-private-tools hidden>
					<button type="button" class="mmafc-button mmafc-button--quiet mmafc-button--small" data-mmafc-rename-open aria-controls="mmafc-rename-list" aria-expanded="false">Rename</button>
					<button type="button" class="mmafc-button mmafc-button--quiet mmafc-button--small mmafc-button--danger" data-mmafc-delete>Delete list</button>
					<form class="mmafc-listtools__rename" id="mmafc-rename-list" data-mmafc-rename hidden>
						<label class="mmafc-visually-hidden" for="mmafc-rename-name">List name</label>
						<input class="mmafc-input" id="mmafc-rename-name" type="text" maxlength="<?php echo (int) FanLists::NAME_MAX; ?>" autocomplete="off" data-mmafc-rename-name>
						<button type="submit" class="mmafc-button mmafc-button--small">Save name</button>
						<button type="button" class="mmafc-button mmafc-button--quiet mmafc-button--small" data-mmafc-rename-cancel>Cancel</button>
					</form>
					<p class="mmafc-status" data-mmafc-tools-status role="status" aria-live="polite"></p>
				</div>
				<ol class="mmafc-rows mmafc-rows--picks" data-mmafc-picks aria-describedby="mmafc-picks-help"></ol>
				<p class="mmafc-hint" id="mmafc-picks-help">Drag a fighter by the handle, or use the arrows. With a keyboard, focus a handle and press the up and down arrow keys; Page Up and Page Down move ten places, Home and End to the top or the bottom.</p>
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
					<button type="button" class="mmafc-button mmafc-button--secondary" data-mmafc-share-image hidden>Create your poster</button>
					<button type="button" class="mmafc-button mmafc-button--quiet" data-mmafc-share-copy hidden>Copy link</button>
				</div>
				<p class="mmafc-status" data-mmafc-share-status role="status" aria-live="polite"></p>
			</div>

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
