<?php
/** CLI controller integration with real hooks and wpdb. Requests use pipes, not network or disk. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!function_exists('test_user')||getenv('YT_NEWS_DISPOSABLE')!=='yes'){exit(2);}
test_user(1);site();initialize_all();
(static function()use($runtime,$wpdb,$local,$sub,$pre,$salt,$recovery){
    [$who,$list]=fixture_scope('visitor@example.invalid');
    [, $other]=fixture_scope('different@example.invalid');
    if($sub->membership($who,$other,false)!==true||!add_option('yt_news_contact_page','100')){throw new RuntimeException('visitor setup');}
    $request=static function(string $type,string $method,array $post=[],array $query=[])use($runtime,$pre,$salt,$who):array{
        $payload=json_encode(['prefix'=>$pre,'salt'=>bin2hex($salt),'subject'=>$who,'method'=>$method,'type'=>$type,'post'=>$post,'query'=>$query],JSON_THROW_ON_ERROR);
        $cmd=[$runtime.'/php','-d','disable_functions=mail','-d','log_errors=0','-d','display_errors=0','-d','zend.exception_ignore_args=1',__DIR__.'/visitor-page.php'];
        $proc=proc_open($cmd,[0=>['pipe','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w'],3=>['pipe','w']],$pipes);
        if(!is_resource($proc)){throw new RuntimeException('visitor process');}
        $sent=fwrite($pipes[0],$payload);fclose($pipes[0]);
        $out=stream_get_contents($pipes[3],4096);fclose($pipes[3]);
        $exit=proc_close($proc);
        if($exit!==0||$sent!==strlen($payload)||!$out){throw new RuntimeException('visitor request failed, exit '.(int)$exit);}
        $r=json_decode($out,true,8,JSON_THROW_ON_ERROR);
        if(!$r['safe']||($method!=='PUT'&&(!$r['noCache']||!$r['help']||$r['status']!==200))){
            throw new RuntimeException('visitor privacy, contact or response mismatch');
        }
        return $r;
    };
    $choices=static function()use($local,$who){
        $grants=array_filter($local->inspect($who)['choices'],fn($c)=>$c['fixture_granted']);
        $ids=array_map('intval',array_column($grants,'id'));sort($ids);return $ids;
    };
    $snapshot=static function()use($recovery){
        $s=$recovery->checkpoint();
        if(is_wp_error($s)){throw new RuntimeException('visitor checkpoint');}
        return $s['checkpoint'];
    };
    $proof=$local->issue_confirmation($who,$list,1,true)['confirmation_token'];
    $unsubscribe=$local->issue_unsubscribe($who,$list)['unsubscribe_token'];
    $before=$snapshot();
    $get=$request('confirmation','GET',[],['token'=>$proof,'step'=>'confirm','confirm'=>'yes']);
    t('A09 S07 confirmation GET ignores proof and never grants',$get['form']&&!$get['confirmed']&&$get['review']===''&&$before===$snapshot());
    t('S07 confirmation rejects unsupported method',$request('confirmation','PUT',['token'=>$proof])['status']===405&&$before===$snapshot());
    $preview=$request('confirmation','POST',['step'=>'preview','token'=>$proof]);
    t('A09 S07 preview POST shows exact Dutch notice and leaves all stores unchanged',$preview['notice']&&$preview['form']&&$preview['review']!==''&&$before===$snapshot());
    $form=['step'=>'confirm','token'=>$proof,'review'=>$preview['review']];
    t('A07 S07 confirmation without affirmative button is rejected',$request('confirmation','POST',$form)['alert']&&$before===$snapshot());
    $form['confirm']='yes';
    t('A10 S07 confirmation rejects a forged review',$request('confirmation','POST',['review'=>str_repeat('f',64)]+$form)['alert']&&$choices()===[]);
    $response=$request('confirmation','POST',$form);
    t('A09 visitor confirmation POST grants only the reviewed scope',$response['confirmed']&&!$response['form']&&$choices()===[$list]&&$sub->detail($who)['row']['status']==='unverified');
    $events=fn()=>count($local->inspect($who)['history']);
    $n=$events();
    t('A10 S07 replay POST rejected without a new grant',$request('confirmation','POST',$form)['alert']&&$n===$events());
    $second=$local->issue_confirmation($who,$other,1,true)['confirmation_token'];
    $next=$request('confirmation','POST',['step'=>'preview','token'=>$second]);
    t('A09 second confirmation uses its own review',$request('confirmation','POST',['token'=>$second,'review'=>$next['review']]+$form)['confirmed']&&$choices()===[$list,$other]);
    $all=['token'=>$unsubscribe,'scope'=>'all'];$one=['scope'=>'list']+$all;
    $before=$snapshot();$get=$request('unsubscribe','GET',[],$all);
    t('A13 S08 unsubscribe GET presents both options without withdrawal',$get['options']&&$get['form']&&$before===$snapshot());
    $err=$request('unsubscribe','POST',['token'=>$proof]+$all);
    t('A15 S08 wrong-purpose unsubscribe POST offers contact without revealing identity',$err['alert']&&$err['help']&&$err['safe']&&$before===$snapshot());
    t('A15 malformed scope rejected without side effects',$request('unsubscribe','POST',['scope'=>['all']]+$all)['alert']&&$before===$snapshot());
    t('A13 S08 list withdrawal POST preserves the other grant',$request('unsubscribe','POST',$one)['withdrawn']&&$choices()===[$other]);
    $n=$events();
    t('A13 S08 repeated list POST is idempotent',$request('unsubscribe','POST',$one)['withdrawn']&&$events()===$n&&$choices()===[$other]);
    t('A14 S08 all-list POST clears remaining grants',$request('unsubscribe','POST',$all)['withdrawn']&&$choices()===[]);
    $n=$events();
    t('A14 S08 repeated global POST is idempotent',$request('unsubscribe','POST',$all)['withdrawn']&&$events()===$n&&$choices()===[]);
})();
