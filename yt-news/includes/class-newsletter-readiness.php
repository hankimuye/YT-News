<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** A fresh, aggregate-only inspection. No result of this class authorizes dispatch. */
final class NewsletterReadiness
{
    private const CHECKS=['approval'=>'unchecked','audience'=>'unchecked','delivery'=>'unchecked',
        'messages'=>'unchecked','queue'=>'unchecked','automatic'=>'unchecked','limits'=>'unchecked'];
    private const COUNTS=['approved'=>0,'messages'=>0,'permissions'=>0,'links'=>0,
        'simulated'=>0,'held'=>0,'skipped'=>0,'uncertain'=>0,'closed'=>0,
        'minute'=>0,'hour'=>0,'wait'=>0,'available'=>0];

    private static function blocked(string $reason): array
    {
        return ['passed'=>false,'checks'=>['approval'=>$reason]+self::CHECKS,'counts'=>self::COUNTS];
    }

    private static function allowed(int $actor): bool
    {
        return $actor>0 && NewsletterApprovals::allowed() && NewsletterApprovals::canOperate()
            && get_current_user_id()===$actor;
    }

    public static function inspect(NewsletterApprovals $approvals,array $decision): array
    {
        global $wpdb;
        $old=$wpdb->suppress_errors(true);
        try {
            $actor=get_current_user_id();
            $guard=RestoreGuard::status($wpdb);
            if (!self::allowed($actor) || $guard['state']!=='open') { return self::blocked('access'); }
            $campaign=$decision['campaign']??null;
            if (!is_string($campaign) || !Campaigns::validId($campaign)) { return self::blocked('unavailable'); }
            $receipt=$approvals->history($campaign);
            if (!is_array($receipt)) { return self::blocked('unavailable'); }
            if ($receipt!==$decision) { return self::blocked('changed'); }

            $checks=self::CHECKS;
            $counts=self::COUNTS;
            $checks['approval']='pass';
            $counts['approved']=$receipt['count'];
            $queue=$approvals->queue();
            $before=$queue->status($campaign);
            $worker=NewsletterWorker::view($campaign);

            self::copies($approvals,$receipt,$checks,$counts);
            $after=$queue->status($campaign);
            $checks['queue']=self::simulation($before,$after,$counts);
            $current=NewsletterWorker::view($campaign);
            $checks['automatic']=match ($current['state']) {
                'running','other'=>$current['state'],
                'idle','paused'=>$worker===$current ? 'pass' : 'blocked',
                default=>'blocked',
            };
            $checks['limits']=self::limits($queue->allowance(),$counts);

            // Never show counts after a change of user, authorization, restore state or approval.
            $latest=$approvals->history($campaign);
            if (!self::allowed($actor) || $guard!==RestoreGuard::status($wpdb)
                || $checks['approval']==='access') { return self::blocked('access'); }
            if (!is_array($latest)) { return self::blocked('unavailable'); }
            if ($latest!==$receipt) { return self::blocked('changed'); }
            return ['passed'=>!array_diff($checks,['pass']),'checks'=>$checks,'counts'=>$counts];
        } catch (\Throwable) {
            return self::blocked('unavailable');
        } finally { $wpdb->suppress_errors($old); }
    }

    /** A new consent review can fail independently of the approved sender and content. */
    private static function review(NewsletterApprovals $approvals,array $receipt,array &$checks): ?int
    {
        $campaign=$receipt['campaign'];
        $selection=$receipt['subscriber_selection'];
        $view=$approvals->review($campaign,$selection);
        if ($view==='selection') {
            $checks['audience']='changed';
            $view=$approvals->queueView($campaign,$selection);
        } elseif (is_array($view)) {
            $checks['audience']='pass';
        }
        if (!self::matches($receipt,$view,$checks) || $checks['audience']!=='pass') { return null; }
        return $view['saved']['counts']['eligible_scopes'];
    }

    private static function copies(NewsletterApprovals $approvals,array $receipt,array &$checks,array &$counts): void
    {
        $permissions=self::review($approvals,$receipt,$checks);
        if ($permissions===null) { return; }
        $campaign=$receipt['campaign'];

        // Rebuild both formats and validate both private links for each current recipient.
        // The existing checker repeats the full consent comparison after the last copy.
        $result=$approvals->checkMessages($campaign,$receipt['digest']);
        if ($result===null || $result['count']!==$receipt['count'] || $result['links']!==2*$receipt['count']
            || $result['permissions']!==$permissions
            || $permissions<$receipt['count'] || $permissions>$receipt['count']*CampaignAudiencePlan::MAX_LISTS) {
            $checks['messages']='failed';
            self::review($approvals,$receipt,$checks);
            return;
        }
        if (!self::matches($receipt,$approvals->queueView($campaign,$receipt['subscriber_selection']),$checks)) { return; }
        $checks['messages']='pass';
        $counts['messages']=$result['count'];
        $counts['permissions']=$permissions;
        $counts['links']=$result['links'];
    }

    /** Check the actual stored contact and transport even if WordPress has cached earlier values. */
    private static function matches(array $receipt,array|string $view,array &$checks): bool
    {
        global $wpdb;
        if (is_string($view)) {
            if ($view==='selection') { $checks['audience']='changed'; $checks['delivery']='unchecked'; }
            elseif (in_array($view,['sender','contact','images','route'],true)) { $checks['delivery']=$view; }
            else { $checks['approval']=$view==='access' ? 'access' : 'unavailable'; $checks['delivery']='unchecked'; }
            return false;
        }
        if ($view['parent']['artifact']->revision!==$receipt['revision']
            || $view['saved']['counts']['unique']!==$receipt['count']) {
            $checks['approval']='changed';
            $checks['delivery']='unchecked';
            return false;
        }
        $page=$wpdb->get_var($wpdb->prepare(
            "SELECT o.option_value FROM %i o JOIN %i p ON p.ID=%d WHERE o.option_name=%s
                AND p.post_type='page' AND p.post_status='publish' AND p.post_password=''",
            $wpdb->options,$wpdb->posts,$view['page'],VisitorContact::OPTION));
        if ($wpdb->last_error!=='' || $page!==(string)$view['page']) {
            $checks['delivery']='contact';
            return false;
        }
        if (!hash_equals($receipt['digest'],$view['digest'])
            || !DeliverySettings::approvalMatches($view['parent'],$view['settings_revision'],false)) {
            $checks['delivery']='changed';
            return false;
        }
        $checks['delivery']='pass';
        return true;
    }

    /** The signed manifest can include old simulations without confirming intent and result rows. */
    private static function simulation(array|false|null $before,array|false|null $after,array &$counts): string
    {
        if ($before===false || $after===false) { return 'unavailable'; }
        if ($before!==$after) { return 'changed'; }
        if ($after===null) { return 'missing'; }
        $total=$counts['approved'];
        if ($after['count']!==$total || !CampaignAudiencePlan::hex($after['revision'])
            || !is_int($after['attempted']) || $after['attempted']<0 || $after['attempted']>$total) {
            return 'unavailable';
        }
        $positions=['held','skipped','simulated','uncertain','closed'];
        $sum=0;
        foreach ($positions as $key) {
            if (!is_int($after[$key]) || $after[$key]<0 || $after[$key]>$total) { return 'unavailable'; }
            $sum+=$after[$key];
        }
        if ($sum!==$total) { return 'unavailable'; }
        foreach ($positions as $key) { $counts[$key]=$after[$key]; }
        foreach (['uncertain','closed','skipped','held'] as $key) {
            if ($counts[$key]) { return $key==='held' ? 'waiting' : $key; }
        }
        return $after['attempted']===$total ? 'pass' : 'legacy';
    }

    /** Report site-wide capacity without reserving a slot. */
    private static function limits(?array $usage,array &$counts): string
    {
        if ($usage===null) { return 'unavailable'; }
        foreach (['minute','hour','wait'] as $key) {
            if (!is_int($usage[$key]) || $usage[$key]<0) { return 'unavailable'; }
            $counts[$key]=$usage[$key];
        }
        $counts['available']=max(0,min(DeliveryBudget::minuteLimit()-$usage['minute'],
            DeliveryBudget::hourLimit()-$usage['hour']));
        return $counts['available']>0 && !$usage['wait'] ? 'pass' : 'wait';
    }
}
