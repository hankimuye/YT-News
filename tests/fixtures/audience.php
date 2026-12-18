<?php
/** Include only in the disposable CLI database runner. All addresses below are synthetic. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !function_exists('test_user') || !function_exists('t')) { exit(2); }

(static function () use ($wpdb, $foundation, $sub, $purpose, $local): void {
    test_user(1);
    $p = $wpdb->prefix.'yt_news_';
    $person = fn(string $email) => (string)$wpdb->get_var($wpdb->prepare("SELECT id FROM `{$p}subscribers` WHERE email=%s",$email));
    $events = fn(string $id) => (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$p}local_consent` WHERE subscriber_id=%s",$id));
    $state = fn($r,string $want) => is_array($r) && ($r['state']??null)===$want;
    $grants = static function(string $id) use ($local): array {
        $choices=$local->inspect($id)['choices'];
        $ids=array_map('intval',array_column(array_filter($choices,fn($r)=>$r['fixture_granted']),'id'));
        sort($ids);return $ids;
    };
    $withCsv = static function(string $text,int $list) use ($purpose) {
        $file=tempnam(sys_get_temp_dir(),'yt-news-fixture-');
        try {file_put_contents($file,"email\n".$text);return $purpose->preview($file,$list,1);}
        finally {unlink($file);}
    };
    // Use separate synthetic peers for each scenario, with distinct keyed slots even under random test salts.
    $peers=[];$prior=$_SERVER['REMOTE_ADDR']??null;
    for($i=1;$i<255 && count($peers)<4;$i++){
        $ip='192.0.2.'.$i;
        $peers[substr(hash_hmac('sha256',inet_pton($ip),wp_salt('nonce')),0,2)]=$ip;
    }
    $peers=array_values($peers);
    $_SERVER['REMOTE_ADDR']=$peers[0];

    $lists=[];
    foreach(['Café','Second','Third','Fourth'] as $label){
        $key=wp_generate_uuid4();
        t('A05 create '.$label,$foundation->create_list($label,'',$key)===true);
        $list=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM `{$p}lists` WHERE request_key=%s",$key));
        t('A06 versioned notice '.$label,$purpose->publish($list,0,'Test opt-in for '.$label,'Test publisher','en')===true);
        $lists[]=$list;
    }
    [$a,$b,$c,$d]=$lists;
    t('P07 replayed list request returns same list',$foundation->create_list('Fourth','',$key)===true &&
        (string)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$p}lists` WHERE request_key=%s",$key))==='1');
    t('S03 conflicting request key refused',err($foundation->create_list('Conflict','',$key))==='request_conflict');
    t('A01 normalization',$sub->create('  Person@EXAMPLE.INVALID ')===true &&
        err($sub->create('Person@example.invalid'))==='subscriber_exists');
    $collision=$person('Person@example.invalid');
    t('A02 case collision retained for review',err($sub->create('person@example.invalid'))==='case_collision' &&
        $sub->detail($collision)['row']['status']==='review' && $person('person@example.invalid')==='');
    t('A03 IDN resolves one identity',$sub->create('sample@bücher.invalid')===true &&
        err($sub->create('sample@xn--bcher-kva.invalid'))==='subscriber_exists');
    t('A03 EAI and controls rejected',err($sub->create('tést@example.invalid'))==='invalid_email' &&
        err($sub->create("test\n@example.invalid"))==='invalid_email');
    t('A17 suppress test record',$sub->create('stop@example.invalid')===true && $sub->suppress($person('stop@example.invalid'))===true);
    $csv=$withCsv("new@example.invalid\nnew@example.invalid\nwrong\nSTOP@example.invalid\nX@example.invalid\nx@example.invalid\nsample@bücher.invalid\n",$a);
    $expected=['new','duplicate','invalid','suppressed','ambiguous','ambiguous','existing'];
    t('A18 mixed preview reconciles with no write',is_array($csv) && array_column($csv['rows'],'state')===$expected && $person('new@example.invalid')==='');
    t('S03 tampered preview rejected',err($purpose->commit($csv['payload'].'x',$csv['sig']))==='import_preview');
    t('S05 excessive CSV row count refused',err($withCsv(str_repeat("extra@example.invalid\n",101),$a))==='import_limit');
    $import=$purpose->commit($csv['payload'],$csv['sig']);$expected[0]='imported';
    t('A18 only valid new address imported',is_array($import) && array_column($import,'state')===$expected);
    $id=$person('new@example.invalid');
    $repeat=$purpose->commit($csv['payload'],$csv['sig']);$expected[0]='existing';
    t('A20 CSV replay preserves one pending association',is_array($repeat) && array_column($repeat,'state')===$expected &&
        count($sub->detail($id)['members'])===1 && $sub->detail($id)['members'][0]['membership']==='pending' && $events($id)===0);
    t('A20 repeated membership remains unique',$sub->membership($id,$b,false)===true &&
        $sub->membership($id,$b,false)===true && count($sub->detail($id)['members'])===2);

    t('A07 no unchecked or unassociated request',err($local->issue_confirmation($id,$a,1,false))==='not_ready' &&
        err($local->issue_confirmation($id,$c,1,true))==='local_scope' && $events($id)===0);
    $issue=$local->issue_confirmation($id,$a,1,true);
    t('A08 request creates assertion and pending intent only',$state($issue,'confirmation_link') && $events($id)===2 && $grants($id)===[]);
    $token=$issue['confirmation_token'];
    t('A12 repeated request hits cooldown',err($local->issue_confirmation($id,$a,1,true))==='local_rate' && $events($id)===2);
    test_user(0);
    t('S07 visitor cannot issue a test link',err($local->issue_confirmation($id,$a,1,true))==='not_ready');
    $review=$local->preview_confirmation($token);
    t('A09 visitor review shows scoped notice and leaves intent pending',is_array($review) && $review['notice']==='Test opt-in for Café' &&
        !str_contains(json_encode($review),'new@example.invalid') && $events($id)===2);
    $tampered=($token[0]==='x'?'y':'x').substr($token,1);
    t('A10 tampered and cross-purpose tokens fail',err($local->preview_confirmation($tampered))==='local_token' &&
        err($local->redeem_unsubscribe($token,'all'))==='unsubscribe_unavailable');
    t('S07 foreign review refused',err($local->redeem_confirmation($token,str_repeat('0',64)))==='local_scope' && $events($id)===2);
    t('A09 visitor confirms reviewed notice',$state($local->redeem_confirmation($token,$review['review']),'fixture_granted'));
    t('A10 consumed proof cannot replay',err($local->redeem_confirmation($token,$review['review']))==='local_token' && $events($id)===3);
    test_user(1);
    t('A09 exact list grant and unchanged subscriber eligibility',$grants($id)===[$a] && $sub->detail($id)['row']['status']==='unverified');
    t('A12 active repeat is idempotent',$state($local->issue_confirmation($id,$a,1,true),'already_granted') && $events($id)===3);
    $verified=gmdate('Y-m-d H:i:s',time()-3600);
    $legacy=fn(bool $ack)=>$local->admit_legacy($id,$b,1,'newsletter_export','TEST-OLD',$verified,$ack);
    t('A19 review requires attestation',err($legacy(false))==='legacy_invalid');
    t('A19 reviewed evidence is distinct and repeat-safe',$state($legacy(true),'legacy_reviewed') && $state($legacy(true),'legacy_reviewed') &&
        $grants($id)===[$a,$b] && count($local->inspect($id)['legacy_records'])===1 && $events($id)===4);
    $link=$local->issue_unsubscribe($id,$a)['unsubscribe_token'];
    $remaining=0;
    do {
        $blocked=$local->issue_confirmation($id,$c,1,true);
        $remaining++;
    } while (err($blocked)==='local_scope' && $remaining<12);
    t('S09 repeated unsupported requests hit the peer limit',err($blocked)==='budget_risk' && $events($id)===4);
    test_user(0);
    t('A15 invalid visitor claim has no effect',err($local->redeem_unsubscribe('invalid','all'))==='unsubscribe_unavailable' &&
        err($local->preview_confirmation($link))==='local_token' && $events($id)===4);
    t('S08 list withdrawal at peer limit is repeat-safe',$state($local->redeem_unsubscribe($link,'list'),'withdrawn') &&
        $state($local->redeem_unsubscribe($link,'list'),'withdrawn') && $events($id)===5);
    test_user(1);t('A13 other grant survives scoped withdrawal',$grants($id)===[$b]);
    test_user(0);
    t('A14 global withdrawal is repeat-safe',$state($local->redeem_unsubscribe($link,'all'),'withdrawn') &&
        $state($local->redeem_unsubscribe($link,'all'),'withdrawn') && $events($id)===6);
    test_user(1);
    t('A14 no legacy or import bypass after withdrawal',err($legacy(true))==='legacy_withdrawn' &&
        $purpose->commit($csv['payload'],$csv['sig'])[0]['state']==='existing' && $grants($id)===[]);
    // Move only synthetic fixture intent times to test boundaries without waiting.
    $age=fn(int $intent)=>$wpdb->update($p.'local_consent',['created_at'=>gmdate('Y-m-d H:i:s',time()-960)],['id'=>$intent,'kind'=>'intent'])===1;
    $_SERVER['REMOTE_ADDR']=$peers[1];
    t('A16 prior request outside cooldown',$age($issue['intent']));
    $new=$local->issue_confirmation($id,$a,1,true);
    t('A16 new explicit request remains pending',$state($new,'confirmation_link') && $grants($id)===[]);
    test_user(0);$fresh=$new['confirmation_token'];$notice=$local->preview_confirmation($fresh);
    t('A16 fresh confirmation succeeds',$state($local->redeem_confirmation($fresh,$notice['review']),'fixture_granted'));
    test_user(1);t('A16 only selected list restored',$grants($id)===[$a]);
    $rev=$foundation::list_revision($foundation->list_detail($a));
    t('A05 rename preserves history',$foundation->edit_list($a,'Renamed','',$rev,true)===true && $grants($id)===[$a]);
    t('S03 stale list editor blocked',err($foundation->edit_list($a,'Stale','',$rev,true))==='list_edit_stale');
    t('A06 updated notice invalidates earlier grant',$purpose->publish($a,1,'New purpose','Test publisher','en')===true && $grants($id)===[]);
    t('A18 old preview fails against changed scope',err($purpose->commit($csv['payload'],$csv['sig']))==='list_unavailable');
    t('A12 add third and fourth associations',$sub->membership($id,$c,false)===true && $sub->membership($id,$d,false)===true);
    $third=$local->issue_confirmation($id,$c,1,true);
    t('A12 fourth request across lists denied',$state($third,'confirmation_link') && err($local->issue_confirmation($id,$d,1,true))==='local_rate');
    test_user(0);
    t('S08 withdrawal still works at mailbox quota',$state($local->redeem_unsubscribe($link,'all'),'withdrawn') &&
        err($local->preview_confirmation($third['confirmation_token']))==='local_token');
    test_user(1);

    $_SERVER['REMOTE_ADDR']=$peers[2];
    t('A10 add expiry fixture',$sub->create('timeout@example.invalid')===true);
    $other=$person('timeout@example.invalid');
    t('A10 associate expiry fixture',$sub->membership($other,$c,false)===true);
    $old=$local->issue_confirmation($other,$c,1,true);
    t('A10 age pending fixture',$state($old,'confirmation_link') && $age($old['intent']));
    $next=$local->issue_confirmation($other,$c,1,true);
    t('A10 superseded proof refused',$state($next,'confirmation_link') && err($local->preview_confirmation($old['confirmation_token']))==='local_token');
    t('A10 expired proof refused',$wpdb->update($p.'local_consent',['expires_at'=>gmdate('Y-m-d H:i:s',time()-1)],['id'=>$next['intent']])===1 &&
        err($local->preview_confirmation($next['confirmation_token']))==='local_expired' && $grants($other)===[]);
    t('A17 set up pending claim',$sub->membership($other,$d,false)===true);
    $pending=$local->issue_confirmation($other,$d,1,true);
    t('A17 complaint invalidates pending claim',$state($pending,'confirmation_link') &&
        $state($local->action('hold',$other,0,0,true,'',0,'complaint'),'fixture_held') &&
        err($local->preview_confirmation($pending['confirmation_token']))==='local_scope');
    t('A17 suppressed case variant cannot be re-added',err($sub->create('Timeout@example.invalid'))==='subscriber_suppressed' &&
        err($local->issue_confirmation($other,$d,1,true))==='local_scope');
    $history=$events($other);
    t('A05 archive keeps block and event history',$foundation->archive_list($d)===true && $local->inspect($other)['status']==='suppressed' &&
        $events($other)===$history && $grants($other)===[]);
    $_SERVER['REMOTE_ADDR']=$peers[3];
    $subject=$person('sample@xn--bcher-kva.invalid');
    t('A06 stage a pending notice revision',$sub->membership($subject,$b,false)===true);
    $pending=$local->issue_confirmation($subject,$b,1,true);
    t('A06 obtain version 1 confirmation',$state($pending,'confirmation_link'));
    test_user(0);$view=$local->preview_confirmation($pending['confirmation_token']);
    test_user(1);
    t('A06 replace notice after visitor review',is_array($view) && $purpose->publish($b,1,'Updated scope','Test publisher','en')===true);
    test_user(0);
    t('A06 old confirmation cannot approve changed scope',
        err($local->redeem_confirmation($pending['confirmation_token'],$view['review']))==='local_scope');
    test_user(1);
    t('A06 scope change left no active grant',$grants($subject)===[] && $events($subject)===2);
    if($prior===null){unset($_SERVER['REMOTE_ADDR']);}else{$_SERVER['REMOTE_ADDR']=$prior;}
})();
