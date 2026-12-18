<?php
/** M02 first editor profile. Run by itself, under CLI. */
declare(strict_types=1);
if (PHP_SAPI!=='cli' || defined('ABSPATH')) {exit(2);}
define('ABSPATH',__DIR__);
function __($s,$d){return $s;}
function esc_html__($s,$d){return htmlspecialchars($s,ENT_QUOTES);}
require dirname(__DIR__,2).'/yt-news/includes/class-newsletter-layout.php';
use YTNews\NewsletterLayout as L;
$count=0;
function check_profile(bool $value,string $label): void {
    global $count;
    if (!$value) {throw new RuntimeException($label);}
    echo 'PASS ' . $label . PHP_EOL;
    ++$count;
}
function item(object $root): object {return $root->children[0]->children[0]->children[0]->children[1];}
foreach (['5.0.58','5.0.59'] as $v) {
    $root=L::starter($v);
    check_profile(L::valid($root,$v),'R01 valid starter');
    $node=item($root);
    $node->props->content='<p>Één &amp; twee<br><strong>Nieuws</strong> ✨</p>';
    check_profile(L::valid($root,$v),'R01 safe text formatting and Unicode');
    foreach (['<script>test</script>','<img src=x>','<p style="color:red">text</p>',
        '<form>','[shortcode]','&#91;shortcode&#93;','{{danger}}',"NUL\0",'bad'."\xff",
        str_repeat('a',32769),null,[],123] as $copy) {
        $node->props->content=$copy;
        check_profile(!L::valid($root,$v),'R02 unsupported copy or type rejected');
    }
    unset($node->props->content);
    check_profile(!L::valid($root,$v),'R01 missing copy cannot create placeholder');
    $node->props->content='Text';
    $node->source=(object)['type'=>'external'];
    check_profile(!L::valid($root,$v),'R02 source blocked');
    unset($node->source);
    foreach (['css','attributes','html_element','link','image','dynamic','__proto__'] as $key) {
        $node->props->$key='unauthorized';
        check_profile(!L::valid($root,$v),'R02 unsupported property blocked');
        unset($node->props->$key);
    }
    $node->type='newsletter';
    check_profile(!L::valid($root,$v),'R02 unsupported element blocked');
    $node->type='text';
    $root->children[]=$node;
    check_profile(!L::valid($root,$v),'R01 unapproved structure blocked');
    array_pop($root->children);
    check_profile(!L::valid($root,'5.0.60'),'R01 different schema requires review');
    check_profile(L::valid($root,$v),'R01 original profile still works');
}
echo 'LAYOUT: '.$count.' passed, 0 failed'.PHP_EOL;
