<?php
// Loaded by wordpress-mail.py only inside the disposable WordPress CLI process.
if (PHP_SAPI !== 'cli' || !defined('H_ROOT') || getenv('YT_NEWS_DISPOSABLE') !== 'yes'
    || function_exists('mail') || function_exists('stream_socket_client') || function_exists('fsockopen')) {
    exit(126);
}
require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';

// WordPress and PHPMailer build the message. There is no call to a transport.
final class NewsCaptureMailer extends WP_PHPMailer
{
    public array $messages = [];
    public string $outcome = 'ok';
    public function postSend()
    {
        $this->messages[] = $this->getSentMIMEMessage();
        if ($this->outcome === 'throw') { throw new RuntimeException('Lost result'); }
        return $this->outcome === 'ok';
    }
}

global $phpmailer;
$original = $phpmailer;
$ordinary = new NewsCaptureMailer(true);
$phpmailer = $ordinary;
// The CLI guard allows only this non-sending mailer in this one process.
$source = \YTNews\NewsletterDrafts::captureSource($draft);
$source['profile']['subject'] = 'Zomer aan zee — vóór de regen 🌿';
$source['profile']['sender'] = 'Tuinclub "De bij" • Édith';
$artifact = \YTNews\NewsletterPreview::current($source)['artifact'];
$to = 'garden+reader@example.invalid';
$id = wp_generate_uuid4();
$issued = time();
$checks = [];
$plain = static fn()=>wp_mail('ordinary@example.invalid', 'Receipt', 'Normal WordPress message');
$plain();

$attempt = static function ($mailer, $destination, $work) use ($artifact, $id, $issued) {
    global $phpmailer;
    $before = $phpmailer;
    $phpmailer = $mailer;
    try {
        return \YTNews\WordPressMail::test($artifact, $destination, $id, $issued, $mailer, $work);
    } finally {
        $phpmailer = $before;
    }
};
$core = static fn(...$args)=>wp_mail(...$args);
$target = new NewsCaptureMailer(true);
$nested = static function ($attributes) use ($plain) {
    if ($attributes['subject'] !== 'Receipt') { $plain(); }
    return $attributes;
};
add_filter('wp_mail', $nested);
$status = $attempt($target, $to, $core);
remove_filter('wp_mail', $nested);
$checks['WordPress builds exactly one test message in memory'] = $status === 'captured' && count($target->messages) === 2;
$checks['The scoped hook restores its mailer fields'] = $target->AltBody === '' && $target->MessageID === ''
    && $target->MessageDate === '' && $target->Encoding === '8bit' && $target->FromName === '' && $target->Body === '' && $target->ContentType === 'text/plain';
$checks['WordPress sees one envelope recipient'] = array_keys($target->getAllRecipientAddresses()) === [$to];

foreach (['extra To'=>static fn($m)=>$m->addAddress('other@example.invalid'),
          'Cc'=>static fn($m)=>$m->addCC('other@example.invalid'),
          'Bcc'=>static fn($m)=>$m->addBCC('other@example.invalid'),
          'changed From'=>static fn($m)=>$m->From='other@example.invalid',
          'extra reply address'=>static fn($m)=>$m->addReplyTo('other@example.invalid'),
          'changed subject'=>static fn($m)=>$m->Subject='Different',
          'changed message'=>static fn($m)=>$m->Body.='Footer',
          'other alternative'=>static fn($m)=>$m->AltBody='Different',
          'extra header'=>static fn($m)=>$m->addCustomHeader('X-Extra','other'),
          'removed test label'=>static fn($m)=>$m->clearCustomHeaders(),
          'changed content type'=>static fn($m)=>$m->isHTML(true),
          'changed charset'=>static fn($m)=>$m->CharSet='iso-8859-1',
          'attachment'=>static fn($m)=>$m->addStringAttachment('body','extra.txt')] as $case=>$change) {
    $probe = new NewsCaptureMailer(true);
    add_action('phpmailer_init', $change);
    $status = $attempt($probe, $to, $core);
    remove_action('phpmailer_init', $change);
    $checks['Block ' . $case . ' before capture'] = $status === 'blocked' && !$probe->messages;
}

$probe = new NewsCaptureMailer(true);
$checks['A non-test address cannot reach WordPress'] = $attempt($probe, 'reader@example.org', $core) === 'blocked'
    && !$probe->messages;
foreach (['false','throw'] as $fault) {
    $probe = new NewsCaptureMailer(true);
    $probe->outcome = $fault;
    $checks['A ' . $fault . ' result after capture is uncertain and never retried'] =
        $attempt($probe, $to, $core) === 'uncertain' && count($probe->messages) === 1
        && $probe->AltBody === '' && $probe->MessageID === '';
}
$preempt = static fn()=>true;
add_filter('pre_wp_mail', $preempt);
$probe = new NewsCaptureMailer(true);
$checks['A preempted true result gives no evidence of capture'] =
    $attempt($probe, $to, $core) === 'uncertain' && !$probe->messages;
remove_filter('pre_wp_mail', $preempt);
$plain();
$checks['All three ordinary messages, including the nested one, remain plain'] = count($ordinary->messages) === 2
    && count(array_filter([...$ordinary->messages, $target->messages[0] ?? ''], static fn($wire)=>str_contains($wire,'Normal WordPress message')
        && !str_contains($wire,'X-YT-News') && !str_contains($wire,'multipart/alternative')
        && !str_contains($wire,'garden+reader'))) === 3;
$checks['No News mail hook survives success, rejection, preemption or exception'] =
    !has_action('phpmailer_init') && $phpmailer === $ordinary;
$phpmailer = $original;
echo json_encode(['checks'=>$checks, 'wire'=>base64_encode($target->messages[1] ?? ''),
    'html'=>base64_encode($artifact->html), 'text'=>base64_encode($artifact->text),
    'to'=>$to, 'id'=>$id] + array_intersect_key($artifact->profile, array_flip(['subject','sender','from','reply'])));
