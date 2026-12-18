<?php
/** Disposable prefixes only. Insert competing calls at the first writer's SQL boundary. */
declare(strict_types=1);
use YTNews\{Foundation, Subscribers, PurposeImport, LocalConsent, RetentionHold, RequestBudget};
if(PHP_SAPI!=='cli'||!function_exists('test_user')||getenv('YT_NEWS_DISPOSABLE')!=='yes'){exit(2);}

test_user(1);
site();
(static function() use ($wpdb,$foundation,$sub): void {
    // MySQL DDL commits implicitly. Leave the first, empty table intact on a failed second DDL.
    $p=$wpdb->prefix.'yt_news_';
    if($foundation->initialize()!==true){throw new RuntimeException('fixture foundation');}
    $interrupt=static function($sql)use($p){
        return str_starts_with($sql,"CREATE TABLE `{$p}memberships`")
            ?"CREATE TABLE `{$p}memberships` LIKE `{$p}deliberately_missing`":$sql;
    };
    add_filter('query',$interrupt,5);
    try{$result=$sub->initialize();}finally{remove_filter('query',$interrupt,5);}
    $saved=get_option(Subscribers::STATE);
    t('P09 interrupted second DDL records a block without advancing version',
        err($result)==='subscriber_schema'&&$saved['phase']==='blocked'&&$saved['version']===0);
    $retry=$sub->initialize();
    t('P09 retry cannot adopt incomplete tables or allow writes',
        err($retry)==='subscriber_recovery'&&!$sub->readiness()['ready']&&get_option(Subscribers::STATE)===$saved&&
        err($sub->create('blocked@example.invalid'))==='not_ready'&&
        $wpdb->get_var("SELECT COUNT(*) FROM `{$p}subscribers`")==='0'&&
        $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$p.'memberships'))==='0');
})();

site();initialize_all();
(static function() use ($wpdb,$foundation,$sub,$purpose,$local): void {
    $p=$wpdb->prefix.'yt_news_';
    [$who,$list]=fixture_scope('race@example.invalid');
    $peer=connect_db($wpdb->prefix);
    $peerSub=new Subscribers($peer,new Foundation($peer));
    $peerImport=new PurposeImport($peer,$peerSub);
    $peerConsent=new LocalConsent($peer,$peerSub,$peerImport);
    if($peer->query('SET SESSION innodb_lock_wait_timeout=1')===false){throw new RuntimeException('fixture timeout');}
    // Execute a second, real service command on another connection while the first is mid-write.
    $overlap=static function(string $prefix,callable $first,callable $second)use($peer){
        $fired=false;$answer=null;
        $listener=static function($sql)use(&$fired,&$answer,$prefix,$second,$peer){
            if(!$fired&&str_starts_with($sql,$prefix)){
                $fired=true;$owner=$GLOBALS['wpdb'];$GLOBALS['wpdb']=$peer;
                try{$answer=$second();}finally{$GLOBALS['wpdb']=$owner;}
            }
            return $sql;
        };
        add_filter('query',$listener,5);
        try{$winner=$first();}finally{remove_filter('query',$listener,5);}
        if(!$fired){throw new RuntimeException('fixture did not reach interleaving');}
        return [$winner,$answer];
    };
    $preview=static function(string $addresses)use($purpose,$list){
        $path=tempnam(sys_get_temp_dir(),'yt-news-fixture-');
        try{file_put_contents($path,"email\n".$addresses);return $purpose->preview($path,$list,1);}
        finally{unlink($path);}
    };
    $batch=$preview("import-a@example.invalid\nimport-b@example.invalid\n");
    $commit=fn($service)=>$service->commit($batch['payload'],$batch['sig']);
    // Admission now holds the marker lock across the entire file. A competing
    // import must fail before any per-row work, even with a valid preview.
    [$out,$parallel]=$overlap("INSERT INTO `{$p}subscribers`",fn()=>$commit($purpose),fn()=>[
        err($commit($peerImport)),
        $peer->get_var("SELECT COUNT(*) FROM `{$p}subscribers`"),
        $peer->get_var("SELECT COUNT(*) FROM `{$p}memberships`")
    ]);
    t('A20 P07 overlapping CSV commits block the complete competing file before any writes',
        is_array($out)&&array_column($out,'state')===['imported','imported']&&$parallel===['marker_busy','1','1']);
    t('A20 retry sees only existing rows and one membership per imported identity',
        array_column($commit($peerImport),'state')===['existing','existing']&&
        $wpdb->get_var("SELECT COUNT(*) FROM `{$p}subscribers`")==='3'&&$wpdb->get_var("SELECT COUNT(*) FROM `{$p}memberships`")==='3');
    $add=fn($service)=>$service->create('one@example.invalid');
    [$out,$parallel]=$overlap("INSERT INTO `{$p}subscribers`",fn()=>$add($sub),fn()=>$add($peerSub));
    $id=subscriber_id('one@example.invalid');
    t('P07 A20 concurrent creation and retry give one identity',$out===true&&err($parallel)==='marker_busy'&&
        err($add($peerSub))==='subscriber_exists'&&is_string($id)&&$wpdb->get_var("SELECT COUNT(*) FROM `{$p}subscribers`")==='4');
    $join=fn($service)=>$service->membership($id,$list,false);
    [$out,$parallel]=$overlap("INSERT INTO `{$p}memberships`",fn()=>$join($sub),fn()=>$join($peerSub));
    t('A20 competing membership writer times out on the parent and safe retry stays unique',
        $out===true&&err($parallel)==='membership_blocked'&&$join($peerSub)===true&&
        array_column($sub->detail($id)['members'],'membership')===['pending']);
    $issue=fn($service)=>$service->issue_confirmation($who,$list,1,true);
    [$out,$parallel]=$overlap("INSERT INTO `{$p}local_consent`",fn()=>$issue($local),fn()=>$issue($peerConsent));
    t('A20 S09 overlapping requests create just one pending intent and no grant',
        is_array($out)&&$out['state']==='confirmation_link'&&err($parallel)==='budget_busy'&&err($issue($peerConsent))==='local_rate'&&
        $wpdb->get_col("SELECT kind FROM `{$p}local_consent` ORDER BY id")===['assert','intent']);
    $token=$out['confirmation_token'];test_user(0);
    $review=$local->preview_confirmation($token)['review'];
    $confirm=fn($service)=>$service->redeem_confirmation($token,$review);
    [$out,$parallel]=$overlap("UPDATE `{$p}local_consent`",fn()=>$confirm($local),fn()=>$confirm($peerConsent));
    test_user(1);
    t('S07 A10 overlapping redemptions consume one proof once',
        is_array($out)&&$out['state']==='fixture_granted'&&err($parallel)==='budget_busy'&&
        $wpdb->get_col("SELECT kind FROM `{$p}local_consent` ORDER BY id")===['assert','intent','grant']);
    $peer->close();

    foreach(['objection','complaint','provider_hold','uncertain'] as $reason){
        $email=$reason.'@example.invalid';
        [$held,$scope]=fixture_scope($email);
        $block=fn()=>$local->action('hold',$held,0,0,true,'',0,$reason);
        $granted=$block();$again=$block();$csv=$preview($email."\n");
        t('A17 repeated '.$reason.' is durable across CSV and new requests',
            is_array($granted)&&$granted['state']==='fixture_held'&&$again===$granted&&
            err($local->issue_confirmation($held,$scope,1,true))==='local_scope'&&$csv['rows'][0]['state']==='suppressed'&&
            $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$p}local_consent` WHERE subscriber_id=%s AND kind='hold' AND state=%s",$held,$reason))==='1');
    }
})();

site();initialize_all();
(static function() use ($wpdb,$sub): void {
    $p=$wpdb->prefix.'yt_news_';
    $then=gmdate('Y-m-d H:i:s',time()-40*86400);
    foreach(['old','preserve','linked'] as $tag){
        if($sub->create($tag.'@example.invalid')!==true){throw new RuntimeException('fixture unused');}
    }
    $wpdb->query($wpdb->prepare("UPDATE `{$p}subscribers` SET created_at=%s,updated_at=%s",$then,$then));
    $old=$sub->unused_preview();
    $held=subscriber_id('preserve@example.invalid');$linked=subscriber_id('linked@example.invalid');
    t('A24 S22 subject hold changes reviewed batch and invalidates prior approval',
        $old['count']===3&&RetentionHold::change_subject($wpdb,$held,true,'new',true)===true&&
        err($sub->cleanup_unused($old['revision'],true))==='unused_changed');
    [, $list]=fixture_scope('owner@example.invalid');
    $stale=$sub->unused_preview();
    t('A24 membership added after review blocks stale cleanup',
        $stale['count']===2&&$sub->membership($linked,$list,false)===true&&err($sub->cleanup_unused($stale['revision'],true))==='unused_changed');
    $approved=$sub->unused_preview();
    $fail=static fn($sql)=>str_starts_with($sql,"INSERT INTO `{$p}privacy_audit`")?"INSERT INTO `{$p}deliberately_missing` (id) VALUES (0)":$sql;
    add_filter('query',$fail,5);
    try{$result=$sub->cleanup_unused($approved['revision'],true);}finally{remove_filter('query',$fail,5);}
    t('S22 P08 failed audit insert rolls back unused profile deletion',
        $approved['count']===1&&err($result)==='audit_unavailable'&&$sub->unused_preview()===$approved);
    t('A24 S22 explicit retry removes only unused profile with one audit record',
        $sub->cleanup_unused($approved['revision'],true)===1&&subscriber_id('old@example.invalid')===null&&
        subscriber_id('preserve@example.invalid')===$held&&subscriber_id('linked@example.invalid')===$linked&&
        $wpdb->get_var("SELECT COUNT(*) FROM `{$p}privacy_audit` WHERE action='unused_cleanup' AND record_count=1")==='1');

    // Seed only synthetic, expired risk buckets and one still-live bucket. Preserve the site admission record.
    $budget=new RequestBudget($wpdb);$live=time();
    $site=$wpdb->get_row("SELECT * FROM `{$p}request_budget` WHERE bucket=0",ARRAY_A);
    for($i=1;$i<=66;$i++){
        $when=$i===66?$live:$live-1800;
        if($wpdb->insert($p.'request_budget',['bucket'=>$i,'timestamps'=>json_encode([$when]),'expires_at'=>gmdate('Y-m-d H:i:s',$when+600)])!==1){throw new RuntimeException('fixture budget');}
    }
    t('S09 risk cleanup stops at 64 expired buckets',
        $budget->expired_risk_count()===65&&$budget->cleanup_expired_risk()===64&&$budget->expired_risk_count()===1);
    t('S09 retry drains remaining expired bucket and preserves site and live risk records',
        $budget->cleanup_expired_risk()===1&&$budget->cleanup_expired_risk()===0&&
        $wpdb->get_col("SELECT bucket FROM `{$p}request_budget` ORDER BY bucket")===['0','66']&&
        $wpdb->get_row("SELECT * FROM `{$p}request_budget` WHERE bucket=0",ARRAY_A)===$site);
})();

(static function() use ($wpdb,$local): void {
    $p=$wpdb->prefix.'yt_news_';
    [$who,$list]=fixture_scope('quota@example.invalid');
    $issue=fn()=>$local->issue_confirmation($who,$list,1,true);
    $history=fn()=>$wpdb->get_var("SELECT COUNT(*) FROM `{$p}local_consent`");
    $reservations=fn()=>$wpdb->get_var("SELECT timestamps FROM `{$p}request_budget` WHERE bucket=0");
    foreach(['minute'=>[30,0],'hour'=>[300,120]] as $period=>[$ceiling,$age]){
        $times=json_encode(array_fill(0,$ceiling,time()-$age));
        $n=$wpdb->update($p.'request_budget',['timestamps'=>$times],['bucket'=>0]);
        t('S09 site '.$period.' quota blocks admission without creating an intent',
            $n===1&&err($issue())==='budget_site'&&$reservations()===$times&&$history()==='0');
    }
    $wpdb->update($p.'request_budget',['timestamps'=>'[]'],['bucket'=>0]);
    $writes=0;
    $fail=static function($sql)use($p,&$writes){
        return str_starts_with($sql,"INSERT INTO `{$p}local_consent`")&&++$writes===2
            ?"INSERT INTO `{$p}deliberately_missing` (id) VALUES (0)":$sql;
    };
    add_filter('query',$fail,5);
    try{$result=$issue();}finally{remove_filter('query',$fail,5);}
    t('P08 S09 failed intent rolls back both assertion and site reservation',
        $writes===2&&err($result)==='local_write'&&$reservations()==='[]'&&$history()==='0');
})();

// Shorten only the signed lifetime in a real, otherwise unchanged two-row CSV preview.
(static function() use ($wpdb,$purpose,$runtime): void {
    $p=$wpdb->prefix.'yt_news_';
    [, $list]=fixture_scope('import-owner@example.invalid');
    $file=tempnam(sys_get_temp_dir(),'yt-news-fixture-');
    try{
        file_put_contents($file,"email\nexpiring@example.invalid\nlater@example.invalid\n");
        $preview=$purpose->preview($file,$list,1);
    }finally{unlink($file);}
    if(!is_array($preview)||array_column($preview['rows'],'state')!==['new','new']){throw new RuntimeException('fixture CSV preview');}
    $submit=static function(int $expires)use($preview,$purpose){
        $payload=json_decode(base64_decode($preview['payload'],true),true,16,JSON_THROW_ON_ERROR);
        $payload['expires']=$expires;
        $signed=base64_encode(wp_json_encode($payload));
        return $purpose->commit($signed,hash_hmac('sha256',$signed,wp_salt('nonce')));
    };
    $counts=fn()=>[$wpdb->get_var("SELECT COUNT(*) FROM `{$p}subscribers`"),$wpdb->get_var("SELECT COUNT(*) FROM `{$p}memberships`")];
    $before=$counts();
    t('A18 S03 signed import expires at its UTC deadline',err($submit(time()))==='import_preview'&&$counts()===$before);

    // Block the list read first, then the new identity insert. The latter must roll back both inserts.
    $fold=hash('sha256','expiring@example.invalid');
    foreach(['list'=>"SELECT id FROM `{$p}lists` WHERE id=$list FOR UPDATE",
             'insert'=>"SELECT id FROM `{$p}subscribers` WHERE folded_key='$fold' FOR UPDATE"] as $stage=>$lock){
        $peer=new mysqli('127.0.0.1','root',trim(file_get_contents($runtime.'/test-password')),DB_NAME,35078);
        $peer->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $peer->begin_transaction();
        // Begin at the start of a UTC second so that the lock is released in the expiry second.
        $clock=microtime(true);$fraction=$clock-floor($clock);
        if($fraction>0.15){usleep((int)((1.02-$fraction)*1000000));}
        $until=time()+2;
        if(!$peer->multi_query("$lock; DO SLEEP(2.35); COMMIT")||$peer->store_result()->num_rows!==($stage==='list'?1:0)){
            throw new RuntimeException('fixture import row lock');
        }
        $writes=0;
        $inspect=static function($sql)use($p,&$writes){
            if(str_starts_with($sql,"INSERT INTO `{$p}subscribers`")||str_starts_with($sql,"INSERT INTO `{$p}memberships`")){$writes++;}
            return $sql;
        };
        add_filter('query',$inspect,5);
        try{$start=microtime(true);$out=$submit($until);$end=microtime(true);}
        finally{
            remove_filter('query',$inspect,5);
            while($peer->more_results()){$peer->next_result();}
            $peer->close();
        }
        t('A18 P08 expired CSV cannot persist rows after an InnoDB '.$stage.' wait',
            $end-$start>1.0&&$start<$until&&$end>=$until&&is_array($out)&&array_column($out,'state')===['blocked','not_processed']&&
            $writes===($stage==='list'?0:2)&&$counts()===$before&&subscriber_id('expiring@example.invalid')===null&&subscriber_id('later@example.invalid')===null);
    }
})();
