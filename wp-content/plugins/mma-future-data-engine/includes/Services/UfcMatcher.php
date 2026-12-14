<?php
namespace MMAF\DataEngine\Services;

/**
 * Deterministic roster matching. Only unambiguous identities are resolved automatically
 * (see tier()); every other candidate still requires an administrator's decision.
 */
final class UfcMatcher {
    /** 3: name and initial variants with the same DOB are name_and_date_of_birth; a DOB that singles out one namesake is not a multiple match. */
    public const VERSION = '3';

    public static function normalize(string $name): string {
        $name=remove_accents(mb_strtolower(trim($name)));
        return trim(preg_replace('/\s+/u',' ',preg_replace('/[^\pL\pN]+/u',' ',$name)));
    }

    private static function latin(string $name): string {
        if(function_exists('transliterator_transliterate')){
            $converted=transliterator_transliterate('Any-Latin; Latin-ASCII',$name);
            if(is_string($converted)){$name=$converted;}
        }
        return self::normalize($name);
    }

    private static function variants(string $name): array {
        $latin=self::latin($name);$tokens=explode(' ',$latin);$variants=[$latin];
        if(count($tokens)>1){
            $surname=array_pop($tokens);$initials=array_map(static fn($token)=>mb_substr($token,0,1),$tokens);
            $variants[]=implode(' ',$initials).' '.$surname;
            $variants[]=implode('',$initials).' '.$surname;
            $tokens[]=$surname;
        }
        if(count($tokens)>2){
            $i=0;$initials='';while(isset($tokens[$i]) && mb_strlen($tokens[$i])===1){$initials.=$tokens[$i];++$i;}
            if($i>1 && isset($tokens[$i])){$variants[]=implode(' ',array_merge([$initials],array_slice($tokens,$i)));}
        }
        if(count($tokens)>1){$sorted=$tokens;sort($sorted,SORT_STRING);$variants[]=implode(' ',$sorted);}
        return array_values(array_unique(array_filter($variants)));
    }

    public static function build_index(array $fighters,array $aliases,array $links=[]): array {
        $index=['fighters'=>[],'exact'=>[],'variant'=>[],'dob'=>[],'links'=>[]];
        foreach($fighters as $fighter){
            if(!empty($fighter['deleted_soft'])){continue;}
            $id=(int)$fighter['id'];$fighter['match_names']=[$fighter['display_name']];$index['fighters'][$id]=$fighter;
        }
        foreach($aliases as $alias){$id=(int)$alias['fighter_id'];if(isset($index['fighters'][$id])){$index['fighters'][$id]['match_names'][]=(string)$alias['alias'];}}
        foreach($index['fighters'] as $id=>&$fighter){
            $fighter['match_names']=array_values(array_unique(array_filter($fighter['match_names'])));
            $canonical=array_shift($fighter['match_names']);sort($fighter['match_names'],SORT_STRING);array_unshift($fighter['match_names'],$canonical);
            $fighter['identity_hash']=hash('sha256',wp_json_encode([$fighter['display_name'],$fighter['date_of_birth']??null,$fighter['gender']??null,$fighter['weight_class']??null,$fighter['match_names']],JSON_UNESCAPED_UNICODE));
            foreach($fighter['match_names'] as $position=>$name){
                $exact=self::normalize($name);if($exact){$index['exact'][$exact][$id]=$position?'alias':'canonical_name';}
                foreach(self::variants($name) as $variant){$index['variant'][$variant][$id]=$position?'alias_variant':'name_variant';}
            }
            if(!empty($fighter['date_of_birth'])){$index['dob'][$fighter['date_of_birth']][$id]=true;}
        }unset($fighter);
        foreach($links as $link){$index['links'][$link['source_key']][(int)$link['fighter_id']]=$link['status'];}
        return $index;
    }

    public static function match(array $source,array $index): array {
        $name=self::normalize((string)($source['display_name']??''));if(!$name){return [];}
        $key=(string)($source['source_key']??'');$sourceDob=(string)($source['date_of_birth']??'');
        $found=[];
        foreach(($index['links'][$key]??[]) as $id=>$status){if($status==='verified' && isset($index['fighters'][$id])){$found[$id]='verified_link';}}
        foreach(($index['exact'][$name]??[]) as $id=>$reason){$found[$id]??=$reason;}
        foreach(self::variants((string)$source['display_name']) as $variant){foreach(($index['variant'][$variant]??[]) as $id=>$reason){$found[$id]??=$reason;}}
        if($sourceDob && isset($index['dob'][$sourceDob])){
            $sourceLatin=self::latin((string)$source['display_name']);$sourceTokens=array_filter(explode(' ',$sourceLatin),static fn($token)=>mb_strlen($token)>=3);
            foreach($index['dob'][$sourceDob] as $id=>$_){
                if(isset($found[$id])){continue;}
                foreach($index['fighters'][$id]['match_names'] as $candidate){
                    $other=self::latin($candidate);$length=max(strlen($sourceLatin),strlen($other));
                    if(!$length || !array_intersect($sourceTokens,array_filter(explode(' ',$other),static fn($token)=>mb_strlen($token)>=3))){continue;}
                    if(levenshtein($sourceLatin,$other)<=2 && 1-levenshtein($sourceLatin,$other)/$length>=0.9){$found[$id]='similar_name_and_date_of_birth';break;}
                }
            }
        }
        $out=[];$multiple=count($found)>1;
        // How many matched fighters share each date of birth: a roster DOB held by exactly one of them settles the namesakes.
        $dobs=array_count_values(array_filter(array_map(static fn($id)=>(string)($index['fighters'][$id]['date_of_birth']??''),array_keys($found))));
        foreach($found as $id=>$reason){
            if(($index['links'][$key][$id]??'')==='different'){continue;}
            $fighter=$index['fighters'][$id];$conflicts=[];$signals=[];$fighterDob=(string)($fighter['date_of_birth']??'');
            if($sourceDob && $fighterDob){
                // A name, an alias or their initial variant (Chris / Christopher Ewert) plus the same full DOB is one person.
                if($sourceDob===$fighterDob && in_array($reason,['canonical_name','alias','name_variant','alias_variant'],true)){$reason='name_and_date_of_birth';}
                elseif($sourceDob!==$fighterDob){$conflicts[]=['type'=>'date_of_birth','source'=>$sourceDob,'fighter'=>$fighterDob];}
            }
            $sourceGender=(string)($source['gender']??'');$fighterGender=(string)($fighter['gender']??'');
            if($sourceGender && $fighterGender && $sourceGender!==$fighterGender){$conflicts[]=['type'=>'gender','source'=>$sourceGender,'fighter'=>$fighterGender];}
            $sourceWeight=self::normalize((string)($source['weight_class']??''));$fighterWeight=self::normalize((string)($fighter['weight_class']??''));
            if($sourceWeight && $fighterWeight){$signals[]=['type'=>$sourceWeight===$fighterWeight?'weight_class_agrees':'weight_class_changed','source'=>$source['weight_class'],'fighter'=>$fighter['weight_class']];}
            $singled=$sourceDob!=='' && $sourceDob===$fighterDob && ($dobs[$sourceDob]??0)===1;
            if($multiple && !$singled){$conflicts[]=['type'=>'multiple_name_matches','count'=>count($found)];}
            $out[]=['fighter_id'=>(int)$id,'reason'=>$reason,'conflicts'=>$conflicts,'signals'=>$signals,'fighter_hash'=>$fighter['identity_hash'],'already_confirmed'=>!empty($fighter['in_ufc'])];
        }
        return $out;
    }

    /** Match reasons that tie the roster row to one person: same name or verified link plus the same date of birth. */
    public const SAFE_REASONS=['name_and_date_of_birth','similar_name_and_date_of_birth','verified_link'];

    /**
     * Automatic decision tier for a stored candidate.
     * confirm: identity proven by name + exact date of birth (or an earlier verified link) with no conflict.
     * reject:  the two dates of birth are at least two calendar years apart, so the match is only a namesake.
     * manual:  everything else stays with the administrator.
     */
    public static function tier(string $reason,array $conflicts): string {
        foreach($conflicts as $conflict){
            if(($conflict['type']??'')!=='date_of_birth' || $reason==='verified_link'){continue;}
            $source=(int)substr((string)($conflict['source']??''),0,4);$fighter=(int)substr((string)($conflict['fighter']??''),0,4);
            if($source>1900 && $fighter>1900 && abs($source-$fighter)>=2){return 'reject';}
        }
        return in_array($reason,self::SAFE_REASONS,true) && !$conflicts ? 'confirm' : 'manual';
    }

    /**
     * True for a UFC-promoted MMA card, by event name. Mirrors the scraper's
     * normalize.is_ufc_promotion() name rule; Road to UFC, Dana White's Contender
     * Series and UFC Fight Pass Invitational (grappling) are not UFC roster bouts.
     */
    public static function is_ufc_event(string $event_name): bool {
        $event=trim(preg_replace('/\s+/u',' ',$event_name));
        return (bool)preg_match('/^UFC(?:\s+(?:\d+|Fight Night|on\b|Vegas\b|[A-Z]{2,4}\b)|\s*:)/i',$event);
    }

    /** Completed professional MMA bouts on UFC cards in a fighter's own stored source history. */
    public static function career_ufc_bouts(array $profile): array {
        if(($profile['status']??'')!=='success'){return [];}
        $out=[];
        foreach((array)($profile['fight_history']??[]) as $row){
            if(!is_array($row) || !self::is_ufc_event((string)($row['event_name']??''))){continue;}
            $sport=strtolower((string)($row['source_sport']??$row['discipline']??''));
            if(($row['is_professional']??false)!==true || $sport!=='mma' || !empty($row['is_cancelled']) || !empty($row['is_upcoming']) || !empty($row['is_exhibition'])){continue;}
            if(!in_array((string)($row['result']??''),['win','loss','draw','no_contest'],true)){continue;}
            $out[]=['event_name'=>(string)$row['event_name'],'date'=>(string)($row['fight_date']??$row['event_date']??''),'event_url'=>(string)($row['event_url']??''),'source_event_id'=>(string)($row['source_event_id']??''),'opponent'=>(string)($row['opponent_name']??''),'result'=>(string)$row['result']];
        }
        usort($out,static fn($a,$b)=>strcmp($b['date'],$a['date']));
        return $out;
    }
}
