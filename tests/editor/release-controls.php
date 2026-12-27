<?php
declare(strict_types=1);

/** No WordPress, database or mail. One process per header to exercise the request cache. */
use YTNews\{AdminTabs,AlphaCleanup,Foundation,RehearsalQueue,Recovery};

if (PHP_SAPI !== 'cli' || defined('ABSPATH') || function_exists('mail') || count($argv)!==2) { exit(2); }
define('ABSPATH', __DIR__.'/');
define('WP_CLI', true);
define('YT_NEWS_ALPHA_CLEANUP', true);
define('YT_NEWS_ALLOW_TEST_RESET', true);
define('YT_NEWS_ALLOW_TEST_RETIREMENT', true);

final class WP_CLI {
    public static array $commands = [];
    public static function add_command(string $name, callable $callback, array $options=[]): void
    {
        self::$commands[]=$name;
    }
}
final class WP_Error {
    public function __construct(public string $code, string $message) {}
}
function __($label, $domain) { return $label==='Alpha %s' ? 'Alfa %s' : $label; }
function get_file_data($path, $headers): array
{
    if (!is_file($path) || $headers!==['build'=>'Version'] || ++$GLOBALS['reads']!==1) {
        throw new RuntimeException('Unexpected header read');
    }
    return ['build'=>$GLOBALS['argv'][1]];
}
foreach (['foundation','admin-tabs','alpha-cleanup','recovery','rehearsal-budget','rehearsal-queue'] as $class) {
    require __DIR__.'/../../yt-news/includes/class-'.$class.'.php';
}

$reads=0;
$alpha=$argv[1]==='0.1.0-alpha.131';
$build=in_array($argv[1],['1.0.0-beta.1','1.0.0-rc.1','1.0.0-rc.2','1.0.0-rc.3','1.0.0-rc.4','1.0.0-rc.5','1.0.0-rc.6','1.0.0-rc.7','1.0.0'],true) || $alpha ? $argv[1] : '';
$recovery=(new ReflectionClass(Recovery::class))->newInstanceWithoutConstructor();
$recovery->register_cli();
$wanted=['yt-news checkpoint'];
if ($alpha) {
    array_push($wanted,'yt-news retirement-plan','yt-news retire-fixtures','yt-news reset-fixtures');
} else {
    // These calls must be rejected before accessing permissions, environment, storage or locks.
    if ($recovery->retirement(str_repeat('0',64),true,true,true)->code!=='retirement_unavailable'
        || $recovery->reset(str_repeat('0',64),true,true)->code!=='reset_confirmation') {
        throw new RuntimeException('Development reset was reachable');
    }
    $queue=(new ReflectionClass(RehearsalQueue::class))->newInstanceWithoutConstructor();
    foreach (['init','claim','interrupt','drill'] as $op) {
        if ($queue->apply('sample',$op,0,'request',1)!=='blocked') { throw new RuntimeException('Drill accepted'); }
    }
}
$label=(new ReflectionMethod(AdminTabs::class,'versionLabel'))->invoke(null);
if (Foundation::build()!==$build || Foundation::alpha()!==$alpha || AlphaCleanup::enabled()!==$alpha
    || $label!==($alpha?'Alfa 131':$build) || WP_CLI::$commands!==$wanted || $reads!==1) {
    throw new RuntimeException('Release controls did not match installed version');
}
echo 'PASS release controls for ',($build ?: 'unrecognized version'),PHP_EOL;
