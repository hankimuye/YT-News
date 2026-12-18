<?php
/** Disposable InnoDB fixture for old suppression markers and retention review. */
declare(strict_types=1);
use YTNews\{MarkerReview as Review, RetentionHold as Hold, SuppressionKeys};
if(PHP_SAPI!=='cli'||!function_exists('test_user')||getenv('YT_NEWS_DISPOSABLE')!=='yes'){exit(2);}

test_user(1);site();initialize_all();
(static function() use ($wpdb,$sub): void {
    $p=$wpdb->prefix.'yt_news_';
    $inspect=fn()=>Review::inspect($wpdb);
    $history=fn($action)=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$p}privacy_audit` WHERE action=%s",$action));
    $rejectAudit=static function(callable $operation)use($p): bool {
        $attempted=false;
        $fail=static function($sql)use($p,&$attempted){
            if(str_starts_with($sql,"INSERT INTO `{$p}privacy_audit`")){
                $attempted=true;
                return "INSERT INTO `{$p}deliberately_missing` (id) VALUES (0)";
            }
            return $sql;
        };
        add_filter('query',$fail,5);
        try{$result=$operation();}finally{remove_filter('query',$fail,5);}
        return $attempted&&is_wp_error($result);
    };
    if($sub->initialize_markers()!==true||$sub->create('kept@example.invalid')!==true){throw new RuntimeException('fixture marker setup');}
    $empty=$inspect();
    t('A24 unverified address alone requires no suppression review',
        is_array($empty)&&$empty['count']===0&&$empty['legacy']===0&&$empty['due']===false);

    // Reproduce a previous-build tombstone, without saving a plaintext address.
    $id=wp_generate_uuid4();$address='Legacy@example.invalid';$then='2022-01-15 17:32:10';
    $fixture=['id'=>$id,'email'=>'','canonical_key'=>hash('sha256','ytnews-erased:'.$id),
        'folded_key'=>hash('sha256',strtolower($address)),'status'=>'erased','created_at'=>$then,'updated_at'=>$then];
    if($wpdb->insert($p.'subscribers',$fixture)!==1){throw new RuntimeException('fixture legacy record');}
    $row=fn()=>$wpdb->get_row($wpdb->prepare("SELECT * FROM `{$p}subscribers` WHERE id=%s",$id),ARRAY_A);
    $legacy=$row();$first=$inspect();
    t('S22 legacy tombstone is counted and blocks case variants before conversion',
        $first['count']===1&&$first['legacy']===1&&$first['due']===true&&$first['last']===''&&
        err($sub->create('LEGACY@example.invalid'))==='subscriber_suppressed');
    $suppressed=subscriber_id('kept@example.invalid');
    if($sub->suppress($suppressed)!==true){throw new RuntimeException('fixture suppression');}
    $both=$inspect();$rev=$both['revision'];
    t('A24 S03 newly suppressed address invalidates previous review and protection forms',
        $both['count']===2&&$both['legacy']===1&&$both['due']===true&&$rev!==$first['revision']&&
        is_wp_error(Review::record($wpdb,$first['revision'],true))&&
        is_wp_error(Review::protect($wpdb,$first['revision'],$address,true))&&$row()===$legacy);
    test_user(2);
    t('S01 S02 ordinary user denied review reads and writes',
        $inspect()===null&&is_wp_error(Review::record($wpdb,$rev,true))&&is_wp_error(Review::protect($wpdb,$rev,$address,true)));
    test_user(1);
    t('S03 review and conversion each require explicit confirmation',
        is_wp_error(Review::record($wpdb,$rev,false))&&is_wp_error(Review::protect($wpdb,$rev,$address,false)));
    t('A23 unrelated and non-test addresses cannot replace the old marker',
        is_wp_error(Review::protect($wpdb,$rev,'different@example.invalid',true))&&
        is_wp_error(Review::protect($wpdb,$rev,'legacy@example.org',true))&&
        $row()===$legacy&&$history('marker_protected')===0&&$history('marker_review')===0);
    $protect=fn()=>Review::protect($wpdb,$inspect()['revision'],$address,true);
    t('S22 active site hold prevents legacy conversion',Hold::change($wpdb,'active','new',true)===true&&is_wp_error($protect())&&$row()===$legacy);
    t('S22 a subject hold still prevents conversion after the site hold is released',
        Hold::change_subject($wpdb,$suppressed,true,'new',true)===true&&
        Hold::change($wpdb,'inactive',Hold::state($wpdb)['revision'],true)===true&&is_wp_error($protect())&&$row()===$legacy);
    if(Hold::change_subject($wpdb,$suppressed,false,Hold::subjects($wpdb)['revision'],true)!==true){throw new RuntimeException('fixture release');}
    $before=$inspect();
    t('S22 P08 failed conversion journal restores original legacy marker',
        $rejectAudit($protect)&&$row()===$legacy&&$inspect()===$before&&$history('marker_protected')===0);
    $result=$protect();$new=$row();$after=$inspect();
    $keys=new SuppressionKeys($wpdb);
    t('A23 S22 explicit retry changes only matching digests and keeps the original removal time',
        $result===true&&$new['canonical_key']===SuppressionKeys::sentinel($id)&&$new['folded_key']!==$legacy['folded_key']&&
        $keys->match($address)===true&&$new===array_replace($legacy,['folded_key'=>$new['folded_key'],'canonical_key'=>$new['canonical_key']])&&
        $after['count']===2&&$after['legacy']===0&&$after['due']===true&&$history('marker_protected')===1);
    t('A23 S03 a repeated protection command cannot rewrite the marker or add an audit event',
        is_wp_error(Review::protect($wpdb,$before['revision'],$address,true))&&$row()===$new&&$history('marker_protected')===1);
    $record=fn()=>Review::record($wpdb,$after['revision'],true);
    t('S22 P08 annual review journal failure leaves the review due',
        $rejectAudit($record)&&$inspect()===$after&&$history('marker_review')===0);
    $result=$record();$reviewed=$inspect();
    t('A24 S22 review retry records one UTC decision with all protections retained',
        $result===true&&$reviewed['count']===2&&$reviewed['legacy']===0&&!$reviewed['due']&&
        $reviewed['last']!==''&&$reviewed['last']<=gmdate('Y-m-d H:i:s')&&$history('marker_review')===1&&$row()===$new);
    t('A23 S22 re-add remains blocked for both keyed and suppressed addresses after review',
        err($sub->create('legacy@EXAMPLE.INVALID'))==='subscriber_suppressed'&&
        err($sub->create('KEPT@example.invalid'))==='subscriber_suppressed'&&$row()===$new);
    if($sub->create('next@example.invalid')!==true||$sub->suppress(subscriber_id('next@example.invalid'))!==true){
        throw new RuntimeException('fixture next marker');
    }
    $changed=$inspect();
    t('A24 S03 a new block triggers fresh review and rejects the previous set',
        $changed['due']===true&&$changed['count']===3&&$changed['revision']!==$reviewed['revision']&&
        is_wp_error(Review::record($wpdb,$reviewed['revision'],true))&&$history('marker_review')===1);
    $public=json_encode([$changed,$wpdb->get_results("SELECT * FROM `{$p}privacy_audit`",ARRAY_A)]);
    t('S20 marker summary and audit omit mailboxes, record identifiers and stored digests',
        !str_contains($public,'@')&&!str_contains($public,$id)&&!str_contains($public,$suppressed)&&
        !str_contains($public,$legacy['folded_key'])&&!str_contains($public,$new['folded_key']));
})();

// Advance the isolated review date without changing a subscriber or their block.
$pending=Review::inspect($wpdb);
t('A24 renewed review binds the expanded set',Review::record($wpdb,$pending['revision'],true)===true&&!Review::inspect($wpdb)['due']);
$current=json_decode(get_option(Review::OPTION),true,8,JSON_THROW_ON_ERROR);
$current['at']=gmdate('Y-m-d H:i:s',time()-367*86400);
update_option(Review::OPTION,json_encode($current));
$overdue=Review::inspect($wpdb);
t('S22 annual threshold reopens review without releasing any blocks',$overdue['due']&&$overdue['count']===3&&err($sub->create('legacy@example.invalid'))==='subscriber_suppressed');
update_option(Review::OPTION,'{bad}');
t('S22 malformed review state blocks edits and preserves suppression',Review::inspect($wpdb)===null&&is_wp_error(Review::record($wpdb,$overdue['revision'],true))&&err($sub->create('legacy@example.invalid'))==='subscriber_suppressed');
