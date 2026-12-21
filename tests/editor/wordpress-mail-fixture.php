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
if (isset($_POST['confirmation'])) {
    // Read the same pending intent as the private download, then release the lock before wp_mail.
    $form = $_POST['confirmation'];
    $issued = (int)$form['issued'];
    $keys = new \YTNews\SuppressionKeys($wpdb);
    if (!$keys->acquire()) { throw new RuntimeException('Fixture lock'); }
    try {
        if ($wpdb->query('START TRANSACTION') === false) { throw new RuntimeException('Fixture read'); }
        $source = $local->captureSource($form['token'], $issued, $form['binding']);
        if ($source && $keys->match($source['email']) !== false) { $source = null; }
    } finally {
        $wpdb->query('ROLLBACK');
        $keys->release();
    }
    $link = admin_url('admin-post.php?action=yt_news_fixture_confirmation') . '#' . $form['token'];
    $message = $source ? \YTNews\ConfirmationMessage::prepare($source, $link, $form['request']) : null;
    $status = $message ? \YTNews\WordPressMail::test($message, $_POST['to'], $form['request'], $issued,
        $ordinary, \Closure::fromCallable('wp_mail'))['status'] : 'unavailable';
    $phpmailer = $original;
    echo json_encode(['status'=>$status, 'calls'=>did_action('phpmailer_init'),
        'to'=>array_keys($ordinary->getAllRecipientAddresses()),
        'wire'=>array_map('base64_encode', $ordinary->messages), 'source'=>$source], JSON_THROW_ON_ERROR);
    exit;
}
// The CLI guard allows only this non-sending mailer in this one process.
$source = \YTNews\NewsletterDrafts::captureSource($draft);
$source['profile']['subject'] = 'Zomer aan zee — vóór de regen 🌿';
$source['profile']['sender'] = 'Tuinclub "De bij" • Édith';
$artifact = \YTNews\NewsletterPreview::current($source)['artifact'];
$to = 'garden+reader@example.invalid';
$id = wp_generate_uuid4();
$issued = time();
$checks = [];
$initialStack = $GLOBALS['wp_current_filter'];
$plain = static fn()=>wp_mail('ordinary@example.invalid', 'Receipt', 'Normal WordPress message');
$test = static function ($mailer, $destination, $work, $expected = null, $budgetMs = 10000) use ($artifact, $id, $issued) {
    global $phpmailer;
    $before = $phpmailer;
    $phpmailer = $mailer;
    try {
        return \YTNews\WordPressMail::test($artifact, $destination, $id, $issued, $mailer, $work, $expected, $budgetMs);
    } finally {
        $phpmailer = $before;
    }
};
$attempt = static fn($mailer, $destination, $work)=>$test($mailer, $destination, $work)['status'];
$core = static fn(...$args)=>wp_mail(...$args);
if (isset($_POST['probe'])) {
    // Keep the callback definition identical across independent WordPress processes.
    add_action('phpmailer_init', static function ($mailer) {
        $mailer->isSMTP();
        $mailer->Host = $_POST['probe'] === 'changed' ? 'new.example.invalid' : 'relay.example.invalid';
        $mailer->Port = 587;
        $mailer->SMTPSecure = 'tls';
    });
    add_action('wp_mail_succeeded', static function () {
        if ($_POST['probe'] === 'slow') { usleep(10_100_000); }
    });
    $probe = new NewsCaptureMailer(true);
    $result = $test($probe, $to, $core, $_POST['expected'] ?? null);
    echo json_encode([$result, count($probe->messages), did_action('phpmailer_init')]);
    exit;
}
$plain();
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

$probe = new NewsCaptureMailer(true);
$replacement = new NewsCaptureMailer(true);
$swap = static function (&$mailer) use ($replacement) { $mailer = $replacement; };
add_action('phpmailer_init', $swap);
$phpmailer = $probe;
$result = \YTNews\WordPressMail::test($artifact, $to, $id, $issued, $probe, $core);
$checks['A replacement mailer is blocked and the original object restored'] =
    $result['status'] === 'blocked' && $result['profile'] === null && $phpmailer === $probe
    && !$probe->messages && !$replacement->messages;
$phpmailer = $ordinary;
remove_action('phpmailer_init', $swap);
$checks['Rejected mail leaves no active WordPress mail action'] =
    !doing_action('phpmailer_init') && $GLOBALS['wp_current_filter'] === $initialStack;

// Simulate a site mail plugin. Its callback stays installed while its settings change.
$settings = ['Mailer'=>'smtp', 'Host'=>'relay.example.invalid', 'Port'=>587, 'SMTPSecure'=>'tls',
    'SMTPAuth'=>true, 'Username'=>'test-user@example.invalid', 'Password'=>bin2hex(random_bytes(24)),
    'SMTPOptions'=>['ssl'=>['verify_peer'=>true]], 'Sender'=>'return@example.invalid', 'Timeout'=>3];
$delay = 0;
$plugin = static function ($mailer) use (&$settings, &$delay) {
    foreach ($settings as $key=>$value) { $mailer->$key = $value; }
    if ($delay) { usleep($delay); }
};
add_action('phpmailer_init', $plugin);
$probe = new NewsCaptureMailer(true);
$initial = $test($probe, $to, $core);
$profile = $initial['profile'];
$checks['A site SMTP plugin can prepare a message on the WordPress path'] =
    $initial['status'] === 'captured' && count($probe->messages) === 1 && $probe->Mailer === 'smtp';
$checks['The captured profile contains only opaque hook and mailer identities'] =
    count($profile) === 2 && preg_match('/\A[a-f0-9]{64}\z/', $profile['hooks'])
    && preg_match('/\A[a-f0-9]{64}\z/', $profile['mailer'])
    && !str_contains(json_encode($initial), $settings['Password']);
add_filter('the_title', '__return_empty_string');
$probe = new NewsCaptureMailer(true);
$same = $test($probe, $to, $core, $profile);
remove_filter('the_title', '__return_empty_string');
$checks['An unrelated filter and a fresh mailer leave the profile valid'] =
    $same === $initial && count($probe->messages) === 1;
$blocked = static fn($result)=>$result['status'] === 'blocked' && $result['profile'] === null;
foreach (['Mailer'=>'mail', 'Host'=>'other.example.invalid', 'Port'=>465, 'SMTPSecure'=>'ssl',
          'Username'=>'different@example.invalid', 'SMTPOptions'=>['ssl'=>['verify_peer'=>false]],
          'Sender'=>'elsewhere@example.invalid', 'Timeout'=>6] as $property=>$changed) {
    $before = $settings[$property];
    $settings[$property] = $changed;
    $probe = new NewsCaptureMailer(true);
    $checks['Block a changed ' . $property . ' before WordPress capture'] =
        $blocked($test($probe, $to, $core, $profile)) && !$probe->messages;
    $settings[$property] = $before;
}
$settings['Host'] = 'updated.example.invalid';
$fresh = $test(new NewsCaptureMailer(true), $to, $core);
$checks['A new explicit test can capture the changed setup'] = $fresh['status'] === 'captured'
    && $fresh['profile']['mailer'] !== $profile['mailer'] && $fresh['profile']['hooks'] === $profile['hooks'];
$profile = $fresh['profile'];
$calls = 0;
$counted = static function (...$args) use (&$calls) { ++$calls; return wp_mail(...$args); };
add_filter('pre_wp_mail', $preempt);
$checks['A new preemption hook stops the attempt before wp_mail'] =
    $blocked($test(new NewsCaptureMailer(true), $to, $counted, $profile)) && !$calls;
remove_filter('pre_wp_mail', $preempt);
foreach ([0, 10001] as $budget) {
    $checks['Reject a WordPress budget of ' . $budget . ' ms before invocation'] =
        $blocked($test(new NewsCaptureMailer(true), $to, $counted, $profile, $budget)) && !$calls;
}
$delay = 120000;
$probe = new NewsCaptureMailer(true);
$checks['A slow mail plugin exhausts the budget before handoff'] =
    $blocked($test($probe, $to, $counted, $profile, 75)) && $calls === 1 && !$probe->messages;
$delay = 0;
$late = static function (...$args) { $ok = wp_mail(...$args); usleep(120000); return $ok; };
$probe = new NewsCaptureMailer(true);
$result = $test($probe, $to, $late, $profile, 75);
$checks['Late success is uncertain and captures only once'] =
    $result['status'] === 'uncertain' && $result['profile'] === null && count($probe->messages) === 1;
$checks['The site plugin still handles ordinary plain mail after a timeout'] =
    $plain() && $ordinary->Host === $settings['Host'] && count($ordinary->messages) === 3
    && !str_contains($ordinary->messages[2], 'X-YT-News') && !str_contains($ordinary->messages[2], 'multipart/alternative');
remove_action('phpmailer_init', $plugin);
$checks['Removing the site SMTP plugin blocks the old profile before wp_mail'] =
    $blocked($test(new NewsCaptureMailer(true), $to, $counted, $profile)) && $calls === 1
    && !has_action('phpmailer_init') && $phpmailer === $ordinary && $GLOBALS['wp_current_filter'] === $initialStack;
$phpmailer = $original;
echo json_encode(['checks'=>$checks, 'wire'=>base64_encode($target->messages[1] ?? ''),
    'html'=>base64_encode($artifact->html), 'text'=>base64_encode($artifact->text),
    'to'=>$to, 'id'=>$id] + array_intersect_key($artifact->profile, array_flip(['subject','sender','from','reply'])));
