<?php if ( ! defined( 'ABSPATH' ) ) { exit; }
$rankings_link = mmaf_site_field( 'primary_link' );
if ( ! is_array( $rankings_link ) || empty( $rankings_link['url'] ) || empty( $rankings_link['title'] ) ) {
    $rankings_link = array( 'url' => mmaf_rankings_url(), 'title' => 'See the full rankings' );
}
$rankings_link_class = 'group inline-flex items-center gap-2 h-10 px-4 rounded-xl bg-white ring-1 ring-black/10 shadow-sm text-slate-700 font-semibold text-sm transition-all duration-200 hover:bg-slate-50 hover:ring-black/15 hover:shadow-md hover:text-[#0B3AA4] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]/35 focus-visible:ring-offset-2 visited:text-slate-700 no-underline';
// Top movers: the biggest rises and the biggest falls, each in its own group.
$mover_groups = array();
foreach ( array( 'risers' => 'Biggest rises', 'fallers' => 'Biggest falls' ) as $mover_key => $mover_label ) {
    if ( ! empty( $movers[ $mover_key ] ) ) { $mover_groups[] = array( 'label' => $mover_label, 'items' => $movers[ $mover_key ] ); }
}
$movers_days = (int) ( $movers['window_days'] ?? 7 );
if ( 'full' === ( $movers['window_coverage'] ?? '' ) ) {
    $movers_period = sprintf( 'Rises and falls over the last %d days.', $movers_days );
} elseif ( 'partial' === ( $movers['window_coverage'] ?? '' ) ) {
    $movers_period = sprintf( 'Rises and falls since the ranking update of %s.', mmaf_display_date( $movers['previous_activated_at'] ?? null ) );
} else {
    $movers_period = sprintf( 'No ranking update in the last %d days. Showing the latest one: %s → %s.', $movers_days, mmaf_display_date( $movers['previous_activated_at'] ?? null ), mmaf_display_date( $movers['current_activated_at'] ?? null ) );
}
$top_five = array_map( static function( $r ) {
    $scoring_stats=$r['scoring_assessment']['career_stats']??$r['scoring_assessment']['period_record']??$r['scoring_assessment']['period_stats']??null;
    $finish_rate=is_array($scoring_stats) && array_key_exists('finish_rate',$scoring_stats)?$scoring_stats['finish_rate']:($r['stats']['finish_rate']??null);
    $last_bout=is_array($scoring_stats) && array_key_exists('last_fight_date',$scoring_stats)?$scoring_stats['last_fight_date']:($r['stats']['last_fight_date']??null);
    return array( 'rank' => $r['rank'], 'name' => $r['display_name'], 'url' => $r['permalink'], 'record' => mmaf_record( mmaf_display_record($r) ), 'weight_class' => ucwords( str_replace( '_', ' ', $r['weight_class'] ) ), 'country' => $r['nationality'] ?: '—', 'finish_rate' => mmaf_display_percent($finish_rate), 'last_bout' => mmaf_display_date( $last_bout ), 'streak' => $r['stats']['streak'], 'score' => mmaf_display_number( $r['score'], 2 ), 'image_data' => $r['image'] );
}, $data['items'] ); ?>
<section id="<?php echo esc_attr( $prefix ); ?>" class="py-16 bg-white">
    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">

        <!-- Top Movers Section -->
        <?php if ( mmaf_site_field( 'show_top_movers' ) ) : ?><div class="mb-20">
            <!-- Header Row -->
            <div class="flex flex-wrap justify-between items-center gap-4 mb-6">
                <h2 class="text-xl md:text-2xl font-extrabold text-slate-900 leading-tight"><?php echo esc_html( mmaf_site_field( 'top_movers_title' ) ); ?></h2>
<?php mmaf_presentation_link( $rankings_link, $rankings_link_class ); ?>
            </div>

<?php if ( in_array( $movers['status'] ?? '', array( 'available', 'unchanged' ), true ) ) : ?><p class="text-xs text-slate-500 mb-6"><?php echo esc_html( $movers_period ); ?> New entries are not counted as movement; fighters who left the ranking are marked.</p><?php endif; ?>
<?php if ( ! $mover_groups ) : ?><p class="text-sm text-slate-500"><?php echo esc_html( $movers['message'] ?? '' ); ?></p><?php endif; ?>
<?php foreach ( $mover_groups as $group_index => $group ) : ?>
            <h3 class="text-sm font-semibold text-slate-700 mb-3<?php echo $group_index ? ' mt-8' : ''; ?>"><?php echo esc_html( $group['label'] ); ?></h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
                <?php foreach ( $group['items'] as $mover ) : ?>
                    <?php
                    $change = (int) $mover['rank_change'];
                    // A fighter who left the list is always marked as out of the ranking, never shown as a plain fall.
                    $dropped_out = ! empty( $mover['dropped_out'] );
                    // Semantic colors: Green #16A34A for gains, Red #DC2626 for losses
                    $delta_text_classes = $change > 0 ? 'text-[#16A34A]' : 'text-[#DC2626]';
                    $sign = $change > 0 ? '+' : '';
                    $places = 1 === abs( $change ) ? 'place' : 'places';
                    // The change counts only fighters listed in both rankings. When fighters joined or left the list in
                    // between, the visible positions moved by a different amount, so only the current one is shown.
                    $positions_match = (int) $mover['previous_rank'] - (int) $mover['current_rank'] === $change;
                    ?>
                    <article class="bg-white rounded-xl ring-1 ring-black/10 shadow-sm p-5 transition-all duration-200 ease-out hover:shadow-md">
                        <a href="<?php echo esc_url( $mover['permalink'] ); ?>"
                           class="block no-underline group visited:text-slate-700">
                            <div class="flex items-center gap-4">
                                <!-- Fighter photo -->
                                <div class="shrink-0 rounded-lg ring-1 ring-black/10 overflow-hidden" style="width: 48px; height: 48px; min-width: 48px; min-height: 48px;">
                                    <?php mmaf_opponent_image( array( 'image' => $mover['image'] ?? null ) ); ?>
                                </div>

                                <!-- Content -->
                                <div class="flex-grow min-w-0">
                                    <h4 class="text-base md:text-lg font-semibold text-slate-900 mb-1.5 truncate group-hover:text-[var(--brand)] transition-colors duration-200">
                                        <?php echo esc_html( $mover['display_name'] ); ?>
                                    </h4>

                                    <!-- Delta as plain text -->
                                    <span class="text-sm font-medium <?php echo esc_attr( $delta_text_classes ); ?>">
                                        <?php if ( $dropped_out ) : ?>Out of the ranking · was #<?php echo (int) $mover['previous_rank']; ?><?php else : ?><?php echo esc_html( $sign . $change . ' ' . $places ); ?> · <?php if ( $positions_match ) : ?>#<?php echo (int) $mover['previous_rank']; ?> → #<?php echo (int) $mover['current_rank']; ?><?php else : ?>now #<?php echo (int) $mover['current_rank']; ?><?php endif; ?><?php endif; ?>
                                    </span>
                                    <?php if ( $dropped_out && ! empty( $mover['reason'] ) ) : ?><span class="block text-xs text-slate-500 mt-0.5"><?php echo esc_html( $mover['reason'] ); ?></span><?php endif; ?>
                                </div>
                            </div>
                        </a>
                    </article>
                <?php endforeach; ?>
            </div>
<?php endforeach; ?>
            <?php if ( ! empty( $movers['new_entries'] ) ) : ?><p class="text-xs text-slate-500 mt-6">New entries: <?php foreach ( $movers['new_entries'] as $index => $entry ) : ?><?php if ( $index ) { echo ' · '; } ?><a class="underline underline-offset-2" href="<?php echo esc_url( $entry['permalink'] ); ?>"><?php echo esc_html( $entry['display_name'] ); ?></a> <span class="font-semibold">New · #<?php echo (int) $entry['current_rank']; ?></span><?php endforeach; ?></p><?php endif; ?>
        </div>

<?php endif; ?>
        <!-- Subtle divider that fades at edges -->
        <div class="h-px w-full mb-8" style="background: linear-gradient(to right, transparent, rgba(0,0,0,0.08) 20%, rgba(0,0,0,0.08) 80%, transparent);"></div>

        <!-- Current Top 5 Section -->
        <div class="mt-12">
            <div class="flex flex-wrap justify-between items-center gap-4 mb-6">
                <h2 class="text-xl md:text-2xl font-extrabold text-slate-900 leading-tight"><?php echo esc_html( mmaf_site_field( 'section_title' ) ); ?></h2>
                <?php mmaf_presentation_link( $rankings_link, $rankings_link_class ); ?>
            </div>
            <?php if ( mmaf_site_field( 'section_description' ) ) : ?><p class="text-sm text-slate-500 mb-6"><?php echo esc_html( mmaf_site_field( 'section_description' ) ); ?></p><?php endif; ?><?php mmaf_render_dates( $data ); ?><?php if ( ! $top_five ) : ?><p>No active rankings are available.</p><?php endif; ?>

            <!-- Top 5 List -->
            <div class="flex flex-col gap-4">
                <?php foreach ($top_five as $fighter): 
                    $rank = $fighter['rank'];
                    
                    // Top 3 get brand accent, #4-5 are neutral
                    $is_top_three = $rank <= 3;
                    $border_classes = $is_top_three 
                        ? 'border-l-4 border-[var(--brand)]' 
                        : 'border-l-4 border-transparent';
                    
                    // Rank badge styling
                    // Top 3: brand tint bg + brand text + brand ring
                    // #4-5: neutral slate styling
                    $rank_base_classes = 'w-12 shrink-0 text-center rounded-lg py-2 font-semibold ring-1';
                    $rank_extra_classes = $is_top_three
                        ? 'bg-[rgba(var(--brand-rgb),0.06)] text-[var(--brand)] ring-[rgba(var(--brand-rgb),0.30)]'
                        : 'bg-slate-50 text-slate-500 ring-black/5';
                    
                ?>
                    <article class="bg-white rounded-xl ring-1 ring-black/10 shadow-sm transition-all duration-200 hover:bg-slate-50/60 hover:ring-black/15 hover:shadow-md cursor-pointer <?php echo esc_attr($border_classes); ?>">
                        <a href="<?php echo esc_url($fighter['url']); ?>" 
                           class="block p-4 sm:p-5 no-underline group focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]/40 focus-visible:ring-offset-2 rounded-xl visited:text-slate-700">
                            <div class="flex flex-col sm:flex-row gap-4 sm:gap-5 sm:items-center">
                                <!-- Left Cluster: Rank + Avatar + Info -->
                                <div class="flex items-center gap-4 flex-grow">
                                    <!-- Rank Badge -->
                                    <div class="<?php echo esc_attr($rank_base_classes . ' ' . $rank_extra_classes); ?>">
                                        <span class="text-lg">#<?php echo esc_html($fighter['rank']); ?></span>
                                    </div>

                                    <!-- Avatar -->
                                    <div class="shrink-0 rounded-xl ring-1 ring-black/10 overflow-hidden" style="width: 56px; height: 56px; min-width: 56px; min-height: 56px;">
                                        <?php mmaf_opponent_image( array( 'image' => $fighter['image_data'] ) ); ?>
                                    </div>

                                    <!-- Fighter Info -->
                                    <div class="flex-grow min-w-0 flex flex-col justify-center gap-1.5">
                                        <h3 class="font-semibold text-slate-900 text-base md:text-lg leading-tight truncate group-hover:text-[var(--brand)] transition-colors duration-200">
                                            <?php echo esc_html($fighter['name']); ?>
                                        </h3>
                                        
                                        <!-- Meta Pills Row -->
                                        <div class="inline-flex gap-2 flex-wrap">
                                            <span class="text-xs px-2.5 py-1 rounded-full bg-slate-50 ring-1 ring-black/5 text-slate-600">
                                                <?php echo esc_html($fighter['record']); ?>
                                            </span>
                                            <span class="text-xs px-2.5 py-1 rounded-full bg-slate-50 ring-1 ring-black/5 text-slate-600 capitalize">
                                                <?php echo esc_html($fighter['weight_class']); ?>
                                            </span>
                                            <span class="text-xs px-2.5 py-1 rounded-full bg-slate-50 ring-1 ring-black/5 text-slate-600">
                                                <?php echo esc_html($fighter['country']); ?>
                                            </span>
                                            <span class="text-xs px-2.5 py-1 rounded-full bg-slate-50 ring-1 ring-black/5 text-slate-600">
                                                <?php echo esc_html($fighter['finish_rate']); ?> finish
                                            </span>
                                        </div>
                                        
                                        <!-- Secondary Meta Line -->
                                        <p class="text-xs text-slate-500 leading-tight truncate mb-0">
                                            Last bout: <?php echo esc_html($fighter['last_bout']); ?>
                                            <span class="mx-1 text-slate-300">•</span>
                                            Streak: <?php echo esc_html($fighter['streak'] ?: '—'); ?>
                                        </p>
                                    </div>
                                </div>

                                <!-- Right Cluster: Score -->
                                <div class="flex sm:flex-col items-center sm:items-end gap-1 sm:flex-shrink-0 self-center min-w-[90px]">
                                    <span class="text-[10px] font-semibold text-slate-400 uppercase tracking-widest">Score</span>
                                    <div class="flex items-baseline gap-0.5">
                                        <span class="text-3xl font-extrabold text-slate-900 tabular-nums leading-none"><?php echo esc_html($fighter['score']); ?></span>
                                    </div>

                                </div>
                            </div>
                        </a>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>

    </div>
</section>
