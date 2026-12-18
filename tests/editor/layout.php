<?php
/** M02 native newsletter profile. Run by itself, under CLI. */
declare(strict_types=1);
if (PHP_SAPI!=='cli' || defined('ABSPATH')) {exit(2);}
define('ABSPATH',__DIR__);
function __($s,$d){return $s;}
function esc_html__($s,$d){return htmlspecialchars($s,ENT_QUOTES);}
require_once dirname(__DIR__,2).'/yt-news/includes/class-newsletter-content.php';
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

    $issue=L::sample($v);
    $section=$issue->children[0];
    [$first,$halves,$last]=$section->children;
    $column=$first->children[0];
    [$headline,$text,$divider]=$column->children;
    $button=$last->children[0]->children[0];
    $item=$button->children[0];
    check_profile(L::issue($issue,$v)==='' && count($halves->children)===2, 'R05 sample opens with two columns');
    $section->props=(object)['style'=>'default','width'=>'default','vertical_align'=>'middle',
        'title_position'=>'top-left','title_rotation'=>'left','title_breakpoint'=>'xl','image_position'=>'center-center'];
    $column->props=(object)['position_sticky_breakpoint'=>'m','image_position'=>'center-center','width_medium'=>''];
    $headline->props=(object)['content'=>'<p>Café <strong>today</strong></p>', 'title_element'=>'h2',
        'text_align'=>'center','image_align'=>'left','image_margin'=>'xsmall','link'=>'https://example.org/news'];
    $text->props=(object)['content'=>'<ol><li><a href="https://example.org/">Explore</a></li></ol>',
        'text_align'=>'right','margin_top'=>'default','margin_bottom'=>'default','column_breakpoint'=>'m'];
    $divider->props=(object)['divider_element'=>'hr','divider_style'=>'small','divider_align'=>'center'];
    $button->props=(object)['text_align'=>'left','grid_column_gap'=>'small','grid_row_gap'=>'small',
        'margin_top'=>'default','margin_bottom'=>'default'];
    $item->props=(object)['button_style'=>'default','icon_align'=>'left','dialog_layout'=>'modal',
        'dialog_offcanvas_flip'=>true,'status'=>'','content'=>'Visit the garden','link'=>'https://example.org/garden/'];
    $item->name='Link one';
    $image=(object)['type'=>'image','props'=>(object)['image'=>'wp-content/uploads/2026/12/garden.png',
        'image_alt'=>'Herbs in bloom', 'image_width'=>'640','image_height'=>320,'link'=>'https://example.org/',
        'margin_top'=>'default','margin_bottom'=>'default','image_svg_color'=>'emphasis','text_align'=>'center']];
    $column->children[]=$image;
    $before=json_encode($issue);
    check_profile(L::valid($issue,$v) && json_encode($issue)===$before,'R08 native defaults and inactive metadata preserved');
    $issue->children[]=L::starter($v)->children[0];
    check_profile(L::valid($issue,$v),'R05 multiple sections and rows');
    $button->children[]=clone $item;
    $button->children[1]->props=(object)['content'=>'Second','link'=>'https://example.org/2','button_style'=>'secondary'];
    check_profile(L::valid($issue,$v),'R05 two buttons accepted');
    $button->children[]=$item;
    check_profile(!L::valid($issue,$v),'R07 third button blocked');
    $button->children=[];
    check_profile(!L::valid($issue,$v),'R07 missing button items blocked');
    $button->children=[$item];
    foreach (['1-2,1-2','1-3,2-3','2-3,1-3'] as $ratio) {
        $halves->props->layout=$ratio;
        foreach (explode(',',$ratio) as $index=>$width) { $halves->children[$index]->props->width_medium=$width; }
        check_profile(L::valid($issue,$v),'R06 approved column pair '.$ratio);
        $halves->children[0]->props->width_medium='';
        check_profile(!L::valid($issue,$v),'R07 conflicting width blocked');
        $halves->children[0]->props->width_medium=explode(',',$ratio)[0];
    }
    $halves->children[]=$column;
    check_profile(!L::valid($issue,$v),'R07 third column blocked');
    array_pop($halves->children);
    $original=$column->children;
    $column->children=[];
    check_profile(!L::valid($issue,$v),'R07 empty column blocked');
    $column->children=$original;
    foreach (['row', 'column', 'panel', 'grid', 'newsletter', 'html', 'video', 'map', 'gallery', 'button_item', null, []] as $kind) {
        $column->children[]=(object)['type'=>$kind];
        check_profile(!L::valid($issue,$v),'R07 nested or unsupported element blocked');
        array_pop($column->children);
    }
    $image->props->image_alt=null;
    $where=L::issue($issue,$v);
    check_profile(str_contains($where,'Section 1 → Row 1 → Column 1 → Image 4') &&
        str_contains($where,'Image Alt'),'R07 missing alternative copy pinpoints the image');
    $image->props->image_alt='Flowers';
    $image->props->image_height='';
    check_profile(L::valid($issue,$v),'R13 automatic proportional image height');
    $bad=[
        [$image,'image_alt','&nbsp;'],[$image,'image_alt','<img>'],[$image,'image','data:image/png;base64,abc'],
        [$image,'image','uploads/private.svg'],[$image,'image_width',0],[$image,'image_height','9000'],
        [$image,'image_width',50.5],[$image,'image_height','50px'],[$image,'image_width',true],
        [$image,'link',null],[$image,'link','javascript:alert(1)'],[$image,'image_svg_inline',true],
        [$text,'content','<p>&nbsp;</p>'],[$headline,'title_element','script'],[$headline,'text_align','justify'],
        [$headline,'content','<a href="https://example.org/">Nested</a>'],[$headline,'link','//example.org'],
        [$divider,'divider_element','svg'],[$divider,'divider_style','icon'],[$button,'status','disabled'],
        [$item,'content','<b>Buy</b>'],[$item,'content',''],[$item,'content','&nbsp;'],[$item,'content',[]],
        [$item,'link','http://example.org'],[$item,'link',''],[$item,'link','#'],[$item,'dialog','HTML'],
        [$item,'button_style','unknown'],[$item,'dialog_offcanvas_flip',1],[$section,'video','private'],
        [$section,'style','alien'],[$section,'attributes',null],[$column,'width_small','1-2'],
        [$halves,'layout','1-4,3-4'],[$halves,'layout',true],
    ];
    foreach ($bad as [$element,$field,$value]) {
        $original=$element->props;
        $element->props=clone $original;
        $element->props->$field=$value;
        check_profile(!L::valid($issue,$v),'R07 invalid '.$element->type.' '.$field.' refused');
        $element->props=$original;
    }
    $image->props->{'CONFIDENTIAL'}='https://example.org/CONFIDENTIAL';
    $error=L::issue($issue,$v);
    check_profile($error!=='' && !str_contains($error,'CONFIDENTIAL'),'R07 untrusted input absent from diagnosis');
    unset($image->props->{'CONFIDENTIAL'});
    $first->children=[null];
    check_profile(!L::valid($issue,$v),'R07 null node blocked');
    $first->children=[$column];
    check_profile(L::valid($issue,$v),'R08 valid source still reusable');

}
// Four structural nodes followed by 246 text leaves.
$large=L::starter($v);
$column=$large->children[0]->children[0]->children[0];
$leaf=$column->children[1];
$column->children=array_fill(0,L::MAX_NODES-4,$leaf);
check_profile(L::valid($large,$v),'R19 node budget inclusive');
$column->children[]=$leaf;
check_profile(!L::valid($large,$v),'R19 one excess node blocked');
$leaf->props->content=str_repeat('a',32000);
$column->children=array_fill(0,16,$leaf);
$last=(object)['type'=>'text','props'=>(object)['content'=>'']];
$column->children[]=$last;
$last->props->content=str_repeat('b',L::MAX_BYTES-strlen(json_encode($large)));
check_profile(L::valid($large,$v),'R19 byte budget inclusive');
$last->props->content.='c';
check_profile(!L::valid($large,$v),'R19 one excess byte blocked');
$large->children=[$large];
check_profile(!L::valid($large,$v),'R19 recursive source refused');
echo 'LAYOUT: '.$count.' passed, 0 failed'.PHP_EOL;
