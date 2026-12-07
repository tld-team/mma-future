<?php
namespace MMAF\DataEngine\CLI;

use MMAF\DataEngine\Services\UfcSigningService;

if(!defined('ABSPATH')){exit;}

final class UfcCommand {
    public static function register(): void {\WP_CLI::add_command('mmaf ufc',self::class);}

    /** Compare saved UFC evidence with current canonical fighters. Default is read-only. */
    public function compare(array $args,array $assoc_args): void {
        if(isset($assoc_args['format']) && $assoc_args['format']!=='json'){\WP_CLI::error('Only --format=json is supported.');}
        if(isset($assoc_args['apply'],$assoc_args['dry-run'])){\WP_CLI::error('Choose --apply or --dry-run.');}
        if(isset($assoc_args['fighter-id']) && (!ctype_digit((string)$assoc_args['fighter-id']) || (int)$assoc_args['fighter-id']<1)){\WP_CLI::error('--fighter-id must be a positive integer.');}
        $service=new UfcSigningService();$fighter_id=(int)($assoc_args['fighter-id']??0);
        if(isset($assoc_args['apply'])){
            \MMAF\DataEngine\Services\RegularImport\WriteGuard::assertAllowed(true);
            $result=['job_id'=>$service->enqueue_compare('wp_cli',$fighter_id),'fighter_id'=>$fighter_id,'status'=>'queued'];
        }else{$result=$service->compare_saved($fighter_id);}
        \WP_CLI::line(wp_json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    }

    /** Display the destination, last imported roster and comparison progress. */
    public function status(array $args,array $assoc_args): void {
        if(isset($assoc_args['format']) && $assoc_args['format']!=='json'){\WP_CLI::error('Only --format=json is supported.');}
        \WP_CLI::line(wp_json_encode((new UfcSigningService())->status(),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    }

    /**
     * Automatic UFC rules: confirm name + exact DOB roster matches (current, former, log-only),
     * reject namesakes born 2+ years apart, and confirm fighters with a completed professional
     * UFC bout in their own stored history. Default is a read-only report.
     *
     * ## OPTIONS
     * [--apply]
     * : Write the decisions and keep the rules on for later imports.
     * [--scope=<scope>]
     * : all, candidates or career. Default all.
     * [--format=<format>]
     * : json (full lists) or summary. Default summary.
     */
    public function resolve(array $args,array $assoc_args): void {
        $format=$assoc_args['format']??'summary';if(!in_array($format,['json','summary'],true)){\WP_CLI::error('Use --format=json or --format=summary.');}
        if(isset($assoc_args['apply'],$assoc_args['dry-run'])){\WP_CLI::error('Choose --apply or --dry-run.');}
        try{$report=(new UfcSigningService())->auto_resolve(isset($assoc_args['apply']),0,(string)($assoc_args['scope']??'all'));}
        catch(\MMAF\DataEngine\Services\RegularImport\ImportException $e){\WP_CLI::error($e->getMessage().' Nothing was changed; run the command again.');}
        if($format==='json'){\WP_CLI::line(wp_json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));return;}
        \WP_CLI::line(($report['mode']==='apply'?'Applied':'Dry run').' · '.wp_json_encode($report['counts']).' · manual by roster status '.wp_json_encode($report['manual_by_roster_status']));
        foreach(['confirm'=>'CONFIRM','career'=>'CAREER','reject'=>'REJECT'] as $key=>$label){
            foreach($report[$key] as $item){
                $flags=(!empty($item['ranked'])?'ranked ':'').(!empty($item['public'])?'public':'private');
                $detail=$key==='career'?$item['latest_ufc_bout'].' ('.$item['ufc_bouts'].' UFC bouts)':($item['roster_name'].' · '.$item['roster_status'].($key==='reject'?' · DOB '.$item['roster_dob'].' vs '.$item['fighter_dob']:''));
                \WP_CLI::line(sprintf('%-8s #%-6d %-28s %-15s %s',$label,$item['fighter_id'],mb_substr((string)$item['fighter'],0,28),$flags,$detail));
            }
        }
        foreach($report['skipped'] as $item){\WP_CLI::line('SKIPPED  '.wp_json_encode($item,JSON_UNESCAPED_UNICODE));}
    }
}
