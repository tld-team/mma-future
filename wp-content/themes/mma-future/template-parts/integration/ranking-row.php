<?php if ( ! defined( 'ABSPATH' ) ) { exit; }  ?>

<tr class="rk-main-row" data-fighter-id="<?php echo esc_attr( $r['fighter_id'] ); ?>">
<td class="rk-td-rank px-4 py-3">
<div class="rk-rank-num font-black tabular-nums" style="font-size:1.15rem;color:#0f172a"><?php echo esc_html( $r['rank']??'—' ); ?></div>

</td>
<td class="px-4 py-3">
<div class="flex items-center gap-3">
<a class="shrink-0 block w-9 h-9 rounded-full overflow-hidden" href="<?php echo esc_url( $r['permalink'] ); ?>" style="border:1px solid #e2e8f0"><?php mmaf_opponent_image( array( 'image' => $r['image'] ) ); ?></a>
<div class="min-w-0">
<a class="rk-fighter-name font-semibold leading-tight block" href="<?php echo esc_url( $r['permalink'] ); ?>" onmouseout="this.style.color='#0f172a'" onmouseover="this.style.color='#0047A8'" style="color:#0f172a;transition:color .15s;text-decoration:none"><?php echo esc_html( $r['display_name'] ); ?></a>
<div class="text-xs mt-0.5 truncate" style="color:#94a3b8;font-style:italic"><?php echo esc_html( $r['nickname'] ? '“' . $r['nickname'] . '”' : '' ); ?></div>
<div class="text-xs font-mono mt-0.5" style="color:#94a3b8;letter-spacing:.06em"><?php echo esc_html( $r['nationality'] ?: '—' ); ?></div>
<?php if ( ! empty( $r['rank'] ) && class_exists( '\MMAF\DataEngine\Services\Notifications\Module' ) ) { /* Only ranked fighters can be followed; provisional rows have no rank. A UFC signing keeps his place until the next activation, but only his existing followers see a button. */ echo \MMAF\DataEngine\Services\Notifications\Module::button( (int) $r['fighter_id'], '', '', empty( $r['in_ufc'] ) ? '' : 'reveal' ); } ?>
</div>
</div>
</td>
<td class="rk-td-division px-4 py-3 text-xs font-medium" style="color:#94a3b8"><?php echo esc_html( ucwords( str_replace( '_', ' ', $r['weight_class'] ) ) ); ?></td>
<td class="rk-score-col px-4 py-3"><span class="tabular-nums" style="font-size:1.1rem;font-weight:900;color:#0047A8"><?php echo esc_html( mmaf_display_number( $r['score']??$r['known_points']??null, 2 ) ); ?></span><?php if(null===($r['score']??null) && null!==($r['known_points']??null)): ?><span class="block text-xs" style="color:#94a3b8">privremeno</span><?php endif; ?></td>
<?php $parts = mmaf_score_parts( $r ); ?>
<td class="rk-part-col rk-part-col--first px-4 py-3 text-right"><?php mmaf_render_score_part( $parts['record'], 'Record points' ); ?></td>
<td class="rk-part-col rk-finishes-cell px-4 py-3 text-right"><?php mmaf_view( 'scoring-finishes', compact( 'r' ) ); ?></td>
<td class="rk-part-col rk-impact-cell px-4 py-3 text-right"><?php mmaf_view( 'opponent-impact', compact( 'r' ) ); ?></td>
<td class="rk-part-col rk-part-col--last px-4 py-3 text-right"><?php mmaf_render_score_part( $parts['age'], 'Age points' ); ?></td>
<td class="rk-streak-col px-4 py-3"><span class="rk-streak" data-streak="<?php echo esc_attr( substr( $r['streak'] ?? '', 0, 1 ) ); ?>"><?php echo esc_html( $r['streak'] ?: '—' ); ?></span></td>
<td class="px-4 py-3 text-sm whitespace-nowrap"><?php echo esc_html( mmaf_display_date( $r['last_fight_date'] ) ); ?></td>
<td class="px-4 py-3">
<button aria-controls="<?php echo esc_attr( $prefix . '_detail_' . $r['fighter_id'] ); ?>" aria-expanded="false" aria-label="<?php echo esc_attr( 'Details for ' . $r['display_name'] ); ?>" class="rk-expand flex items-center justify-center w-9 h-9 rounded-lg" data-rk-expand="" style="border:1px solid #e2e8f0;background:#fff;color:#64748b" type="button">
<svg class="rk-chev w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewbox="0 0 24 24"><path d="M19 9l-7 7-7-7" stroke-linecap="round" stroke-linejoin="round"></path></svg>
</button>
</td>
</tr>
<tr class="rk-detail-row" data-rk-detail="" id="<?php echo esc_attr( $prefix . '_detail_' . $r['fighter_id'] ); ?>">
<td colspan="11">
<div class="rk-detail-content flex flex-wrap items-center gap-8 px-5 py-5"><?php mmaf_view( 'ranking-detail', compact( 'r', 'breakdown' ) ); ?></div>
</td>
</tr>
