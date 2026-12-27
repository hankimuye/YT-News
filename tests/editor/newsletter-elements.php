<?php
declare(strict_types=1);

use YTNews\{NewsletterProfile as P,NewsletterLayout as L,NewsletterRenderer as R,NewsletterElements as E};
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(1); }
define('ABSPATH', __DIR__.'/');
foreach (['newsletter-profile','newsletter-content','newsletter-layout','newsletter-media',
    'email-html','email-text','newsletter-renderer'] as $file) {
    require __DIR__.'/../../yt-news/includes/class-'.$file.'.php';
}
function __(string $s, string $domain): string { return $s; }
function check(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo "PASS $message\n";
}
function node(string $type, array $props = [], array $children = []): object {
    return (object)['type'=>$type,'props'=>(object)$props,'children'=>$children];
}
function record(array $blocks): array {
    $layout = node('layout', [], [node('section', [], [node('row', [], [node('column', [], $blocks)])])]);
    $layout->version = '5.0.59';
    return ['id'=>7, 'revision'=>3, 'theme'=>$layout->version, 'layout'=>$layout, 'profile'=>P::defaults('Weekly')];
}
$images = $pictures = [];
foreach (['Cover','Harbour','Sea','Evening'] as $i=>$alt) {
    $src = 'wp-content/uploads/2026/12/test-'.$i.'.jpg';
    $images[] = ['src'=>$src, 'url'=>'https://example.org/'.$src, 'mime'=>'image/jpeg', 'attachment_id'=>1+$i,
        'width'=>800,'height'=>420,'variant'=>'full','sha256'=>hash('sha256',$alt),'bytes'=>12290];
    $pictures[] = ['image'=>$src,'image_alt'=>$alt];
}
$url = 'https://example.org/story?a=1&b=2';
$blocks = [
    node('panel', $pictures[0]+['title'=>'Cover story','meta'=>'Today','content'=>'Our <b>editor</b> writes.','link'=>$url,'link_text'=>'Open the story']),
    node('grid', ['grid_medium'=>'2'], [
        node('grid_item', $pictures[1]+['title'=>'First card','link'=>$url]),
        node('grid_item', ['title'=>'Second card']), node('grid_item', ['content'=>'Odd last card']),
    ]),
    node('gallery', [], [node('gallery_item', $pictures[2]+['title'=>'First photo','link'=>$url]),node('gallery_item', $pictures[3])]),
    node('quotation', ['content'=>'<p>Quoted words</p>','author'=>'Author','footer'=>'Source','link'=>$url]),
    node('list', [], [node('list_item', ['content'=>'<p>List one</p>','link'=>$url]),node('list_item',['content'=>'List two'])]),
    node('description_list', [], [node('description_list_item', ['title'=>'Term','content'=>'Definition','meta'=>'Extra','link'=>$url])]),
    node('alert', ['title'=>'Notice','content'=>'Please read','link'=>$url]),
    node('accordion', [], [node('accordion_item',['title'=>'Question','content'=>'Expanded answer','link'=>$url]),
        node('accordion_item', ['title'=>'Question two','content'=>'Another answer','link'=>$url,'link_text'=>'Learn more'])]),
    node('text',['content'=>'After the cards']),
];
$r = record($blocks);
$source = json_encode($r['layout']);
$result = R::render($r,$images);
check($result['issue']==='' && count(E::BLOCKS)===8, 'Eight additional native elements render. '.$result['issue']);
$mail = $result['artifact'];
check($source === json_encode($r['layout']) && $mail->digest === R::render($r,$images)['artifact']->digest, 'Rendering leaves native source intact and produces repeatable bytes');
foreach (['html','text'] as $key) {
    $last = -1;
    foreach (['Cover story','Today','Open the story','First card','Second card','Odd last card','First photo','Evening',
        'Quoted words','Author','Source','List one','List two','Term','Definition','Notice','Please read','Question',
        'Expanded answer','Another answer','Learn more','After the cards'] as $copy) {
        $pos = strpos($mail->$key,$copy);
        if ($pos === false || $pos <= $last) { throw new RuntimeException($key.' missing or reordered '.$copy); }
        $last = $pos;
    }
    check(true, $key.' preserves all captions, links, expanded answers and reading order');
}
check(str_contains($mail->html,'<blockquote') && str_contains($mail->html,'<ul') && substr_count($mail->html,'class="yt-col')===4
    && substr_count($mail->html,'<img')===4 && str_contains($mail->html,'?a=1&amp;b=2')
    && !preg_match('/<script|<details|data-uk-|uk-accordion|onclick/i',$mail->html)
    && str_contains($mail->text,'- List one ('.$url.')'), 'Responsive pairs, real bullets, plain links and no interactive widgets');
$solo = R::render(record([node('image',$pictures[0] + ['image_width'=>'200'])]),[$images[0]])['artifact'];
preg_match_all('/<img [^>]+>/', $mail->html . $solo->html, $tags);
// The 600px profile leaves 552px after padding, or 268px in each half after the gap.
foreach ([552,268,268,268,200] as $index=>$width) {
    $tag = $tags[0][$index] ?? '';
    $height = (int)round($width * 420 / 800);
    if (!str_contains($tag, 'width="'.$width.'" height="'.$height.'"')
        || !str_contains($tag, 'width:100%;max-width:'.$width.'px;height:auto')) {
        throw new RuntimeException('Incorrect responsive sizing for image '.$index);
    }
}
check(count($tags[0])===5, 'Panel, Grid, Gallery and Image scale to fit with proportional heights and respect a smaller chosen width');
$dutch = $r;
$dutch['profile']['lang'] = 'nl';
$translated = R::render($dutch, $images)['artifact'];
check(substr_count($mail->html,'Read more')===3 && substr_count($mail->text,'Read more')===3
    && substr_count($translated->html,'Lees verder')===3 && substr_count($translated->text,'Lees verder')===3
    && str_contains($translated->text,'Learn more'), 'Grid, Gallery and Accordion keep default buttons and explicit link labels');
check(!R::render($r,array_reverse($images))['artifact'], 'Reordered picture manifest refused');
$split = record([node('headline',['content'=>'Intro'])]);
$splitRow = $split['layout']->children[0]->children[0];
$splitRow->props->layout = '1-2,1-2';
$splitRow->children = [node('column',['width_medium'=>'1-2'],[$blocks[1]]),node('column',['width_medium'=>'1-2'],[$blocks[2]])];
$splitMail = R::render($split,array_slice($images,1))['artifact'];
check($splitMail && substr_count($splitMail->html,'class="yt-col')===2 && str_contains($splitMail->text,'Odd last card'), 'Split columns stack cards without nesting more columns');
$bad = [
    node('panel',['title'=>'Example','video'=>'https://example.org/a.mp4']),node('panel',['content'=>'<script>no</script>']),
    node('grid',[],[node('gallery_item',$pictures[0])]),node('gallery',[],[node('gallery_item',['title'=>'Empty'])]),
    node('accordion',[],[]),node('quotation',['author'=>'Missing quote']),node('alert',['title'=>'Check','link'=>'javascript:void(0)']),
    node('list',[],[node('list_item',['content'=>'<a href="https://example.org/">Nested</a>','link'=>$url])]),
    node('description_list',[],[node('description_list_item',['title'=>'Entry','meta'=>['context']])]),
    node('accordion',[],[node('accordion_item',['title'=>'Missing answer'])]),
    node('grid',['show_content'=>false],[node('grid_item',['title'=>'Hidden'])]),
    node('panel',['title'=>'Unsafe','image_alt'=>false,'image'=>$pictures[0]['image']]),
];
foreach ($bad as $index=>$block) {
    if (!L::draftIssue(record([$block])['layout'],'5.0.59')) { throw new RuntimeException('Accepted invalid node '.$index); }
}
check(true, 'Hidden settings, invalid nesting, embeds, malformed labels and unsafe links refused');
$draft = record([node('panel',['image'=>$pictures[0]['image']])])['layout'];
check(!L::draftIssue($draft,'5.0.59') && str_contains(L::issue($draft,'5.0.59'),'Panel 1') && !L::valid($draft,'5.0.59'),
    'Only the preliminary media lookup tolerates an absent description');

// Generated wrappers must not spend an individual field's byte or token allowance.
$maxCopy = str_repeat('x',32768);
$largeList = node('list',[],[
    node('list_item',['content'=>$maxCopy,'link'=>$url]),
    node('list_item',['content'=>'<b>Second item</b>']),
]);
$largeMail = R::render(record([$largeList]),[])['artifact'];
check($largeMail && str_contains($largeMail->html,'?a=1&amp;b=2') && str_contains($largeMail->html,$maxCopy.'</a></li><li><b>Second item</b>')
    && str_contains($largeMail->text,"- $maxCopy ($url)\n- Second item"), 'A full-size linked item and the following bullet survive both alternatives');
$largeAlerts = R::render(record([
    node('alert',['content'=>$maxCopy,'title'=>'Details','link'=>$url]),
    node('alert',['content'=>$maxCopy,'link'=>$url]),
]),[])['artifact'];
check($largeAlerts && substr_count($largeAlerts->html,$maxCopy)===2 && substr_count($largeAlerts->text,$maxCopy)===2
    && str_contains($largeAlerts->text,"Details ($url)\n\n$maxCopy") && str_contains($largeAlerts->text,"$maxCopy\n\n$url"),
    'A maximum-size Alert retains a linked title or trailing URL');
$dense = str_repeat('<br>',2047).'x';
check(R::render(record([node('alert',['title'=>'Announcement','content'=>$dense])]),[])['artifact'] !== null,
    'The Alert title does not consume authored formatting tokens');
foreach ([$maxCopy.'x', $dense.'<br>', str_repeat('<i>',17).'x'.str_repeat('</i>',17)] as $invalid) {
    foreach ([node('alert',['content'=>$invalid]),node('list',[],[node('list_item',['content'=>$invalid])])] as $block) {
        if (L::valid(record([$block])['layout'],'5.0.59')) { throw new RuntimeException('Accepted oversized field'); }
    }
}
check(true, 'Each Alert body and List item still enforces byte, token and nesting limits independently');

// 15 × 2046 + 2044 authored tokens, 32 li tags and two ul tags total exactly 32,768.
$items = array_fill(0,15,node('list_item',['content'=>str_repeat('<i>x</i>',682)]));
$items[] = node('list_item',['content'=>str_repeat('<i>x</i>',681).'z']);
$fullList = node('list',[],$items);
$next = node('text',['content'=>'One more token']);
check(R::render(record([$fullList]),[])['artifact'] !== null
    && str_contains(R::render(record([$next,$fullList]),[])['issue'],'Simplify the text formatting')
    && str_contains(R::render(record([$fullList,$next]),[])['issue'],'Simplify the text formatting'),
    'List structure and adjacent elements share the full newsletter token budget');
$tooLarge = node('list',[],array_fill(0,4,node('list_item',['content'=>$maxCopy])));
check(str_contains(R::render(record([$tooLarge]),[])['issue'],'100 KiB'), 'A valid large List still respects the total email size limit');
