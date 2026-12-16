<?php
/** Render the real template with editorial fields supplied by a small fixture. */
define('ABSPATH',dirname(__DIR__,2).'/');
function add_action(...$args) {}
function get_template_directory(){return ABSPATH.'wp-content/themes/mma-future';}
function esc_html($value){return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function esc_attr($value){return esc_html($value);}
function esc_url($value){return esc_html($value);}
function mmaf_site_field($name){return $GLOBALS['overview_fields'][$name]??null;}
function mmaf_rankings_url(){return 'https://example.test/all-rankings/';}
function mmaf_display_date($value){return $value;}
function mmaf_render_dates($data){}
require get_template_directory().'/inc/presentation.php';
function overview_check($ok,$message){if(!$ok){throw new RuntimeException($message);}echo "PASS: $message\n";}
function overview_render($show,$link=null,$coverage='full'): array {
    $GLOBALS['overview_fields']=['show_top_movers'=>$show,'primary_link'=>$link,'top_movers_title'=>'Ranking movers','section_title'=>'The leaders'];
    $movers=['status'=>'available','window_days'=>7,'window_coverage'=>$coverage,'previous_activated_at'=>'2026-10-12','current_activated_at'=>'2026-10-14','risers'=>[
        ['display_name'=>'Rising fixture','rank_change'=>4,'previous_rank'=>5,'current_rank'=>1,'permalink'=>'/rising/','image'=>['url'=>'https://example.test/rising.jpg']],
        ['display_name'=>'Shifted fixture','rank_change'=>1,'previous_rank'=>8,'current_rank'=>9,'permalink'=>'/shifted/','image'=>null],
    ],'fallers'=>[
        ['display_name'=>'Falling fixture','rank_change'=>-4,'previous_rank'=>1,'current_rank'=>5,'permalink'=>'/falling/','image'=>null],
        ['display_name'=>'Signed fixture','rank_change'=>-3,'previous_rank'=>2,'current_rank'=>null,'direction'=>'out','dropped_out'=>true,'label'=>'Out of the ranking','reason'=>'Signed with the UFC','permalink'=>'/signed/','image'=>null],
    ]];
    $data=['items'=>[]];$prefix='fixture';ob_start();
    require get_template_directory().'/template-parts/integration/home-rankings.php';
    $html=ob_get_clean();$doc=new DOMDocument();@$doc->loadHTML($html);
    return [$html,new DOMXPath($doc)];
}
[$html,$xpath]=overview_render(false);
overview_check($xpath->query('//h2[text()="The leaders"]/following-sibling::a[@href="https://example.test/all-rankings/"]')->length===1,'the leaders always have a rankings CTA even when movers are hidden and no editorial link is set');
[$html,$xpath]=overview_render(true);
overview_check($xpath->query('//a[@href="https://example.test/all-rankings/"]')->length===2,'each ranking section has its own CTA');
overview_check(str_contains($html,'+4 places · #5 → #1') && str_contains($html,'-4 places · #1 → #5'),'both movement directions display their signed change and positions');
overview_check($xpath->query('//a[@href="/falling/"]//span[contains(@class,"text-[#DC2626]")]')->length===1 && $xpath->query('//a[@href="/rising/"]//span[contains(@class,"text-[#16A34A]")]')->length===1,'a decline uses the loss treatment and a rise the gain treatment');
$groups=array_map(static fn($node)=>trim($node->textContent),iterator_to_array($xpath->query('//h3')));
overview_check($groups===['Biggest rises','Biggest falls'],'rises and falls are separate groups, rises first');
overview_check($xpath->query('//h3[text()="Biggest rises"]/following-sibling::div[1]//article')->length===2 && $xpath->query('//h3[text()="Biggest falls"]/following-sibling::div[1]//a[@href="/falling/"]')->length===1,'each group lists only its own direction');
overview_check($xpath->query('//a[@href="/rising/"]//img[@src="https://example.test/rising.jpg"]')->length===1 && $xpath->query('//a[@href="/falling/"]//span[contains(@class,"mmaf-avatar--placeholder")]')->length===1,'a mover shows the fighter photo, or the neutral placeholder without one');
overview_check(str_contains($html,'Rises and falls over the last 7 days. New entries are not counted as movement; fighters who left the ranking are marked.'),'a full window is described as the last 7 days');
overview_check($xpath->query('//a[@href="/signed/"]//span[contains(@class,"text-[#DC2626]") and contains(.,"Out of the ranking") and contains(.,"was #2")]')->length===1 && str_contains($html,'Signed with the UFC') && !str_contains($html,'-3 places'),'a fighter who left the ranking is marked as out, with the reason, never as a plain fall');
[$html]=overview_render(true,null,'partial');
overview_check(str_contains($html,'Rises and falls since the ranking update of 2026-10-12.'),'a shorter comparable history names the update it starts from');
[$html]=overview_render(true,null,'none');
overview_check(str_contains($html,'No ranking update in the last 7 days. Showing the latest one: 2026-10-12 → 2026-10-14.'),'without an update in the window the latest update is shown and labelled');
overview_check(str_contains($html,'+1 place · now #9') && !str_contains($html,'#8'),'a change that newcomers offset shows only the current position, with a singular place');
[$html,$xpath]=overview_render(true,['url'=>'https://example.test/custom-rankings/','title'=>'Explore rankings','target'=>'_blank']);
overview_check($xpath->query('//a[@href="https://example.test/custom-rankings/" and @target="_blank" and @rel="noopener noreferrer"]')->length===2,'both CTAs preserve the configured editorial link and safe target');
