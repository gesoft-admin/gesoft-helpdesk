<?php
/**
 * The official RustDesk app: the delivery choice, what the panel shows for it,
 * which chat visitor address may be unlocked, and the backend's admission.
 *
 * Run it on a test instance, from the FreeScout root, as the web user:
 *
 *     sudo -u www-data php Modules/GesoftRemoteSupport/Tests/official.php --test-instance
 *
 * The first checks need no database writes. The rest opens a throwaway
 * conversation, writes chat sessions for it, and — when the module is
 * configured — starts a real official session in the helpdesk-rust service it
 * points at, unlocks an address and closes it. Everything is deleted at the
 * end. Never point it at production.
 */

$root = getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Conversation;
use Modules\GesoftRemoteSupport\Entities\RemoteSession;
use Modules\GesoftRemoteSupport\Http\Controllers\GesoftRemoteSupportController;
use Modules\GesoftRemoteSupport\Services\HelpdeskClient;

$pass = 0; $fail = 0;
function check($label, $got, $want) {
    global $pass, $fail;
    if ($got === $want) { $pass++; printf("  ok    %-70s %s\n", $label, var_export($got, true)); }
    else { $fail++; printf("  FAIL  %-70s got: %s  wanted: %s\n", $label, var_export($got, true), var_export($want, true)); }
}

/** A protected method of the controller, called as the controller would. */
function call_protected($name, ...$args) {
    $m = new ReflectionMethod(GesoftRemoteSupportController::class, $name);
    $m->setAccessible(true);

    return $m->invoke(new GesoftRemoteSupportController(), ...$args);
}

echo "GesoftRemoteSupport — the official RustDesk app\n\n";

// ------------------------------------------------------------ delivery choice
$ask = function ($value) {
    return call_protected('delivery', new Illuminate\Http\Request(['delivery' => $value]));
};
config(['gesoftremotesupport.official_delivery' => false, 'gesoftremotesupport.store_delivery' => false]);
check('official is not sent while it is not offered', $ask('official'), null);
config(['gesoftremotesupport.official_delivery' => true]);
check('official is sent once it is offered', $ask('official'), 'official');
check('the store still needs its own switch', $ask('store'), null);
check('anything else is the usual exe', $ask('cd'), null);

// ------------------------------------------------- a start that never finished
$start = new RemoteSession(['conversation_id' => 0, 'status' => RemoteSession::STATUS_STARTING]);
$start->started_at = now();
check('a start under way keeps Start off', $start->toState()['is_busy'], true);
$start->started_at = now()->subSeconds((int) config('gesoftremotesupport.start_lock_seconds', 60) + 1);
check('one whose request died gives Start back', $start->toState()['is_busy'], false);
check('  and does not go on saying it is starting', $start->statusLabel(), __('Not started'));

// -------------------------------------------- what the backend's answers mean
class ScriptedClient extends HelpdeskClient
{
    public $answers = [];

    protected function request($method, $path, array $json = null)
    {
        $answer = array_shift($this->answers);
        if ($answer instanceof Exception) {
            throw $answer;
        }

        return $answer;
    }
}
$scripted = function (array $answers, $call) {
    $c = new ScriptedClient();
    $c->answers = $answers;
    try {
        $row = $c->$call(7);

        return $row === null ? 'ended' : $row['status'];
    } catch (Modules\GesoftRemoteSupport\Exceptions\HelpdeskException $e) {
        return $e->meansAlreadyGone() ? 'gone' : 'error';
    }
};
$err = function ($kind) {
    return new Modules\GesoftRemoteSupport\Exceptions\HelpdeskException($kind, 'scripted');
};
$X = Modules\GesoftRemoteSupport\Exceptions\HelpdeskException::class;
check('a running session is found', $scripted([['id' => 7, 'status' => 'READY']], 'findById'), 'READY');
check('a closed one has ended', $scripted([['id' => 7, 'status' => 'CLOSED']], 'findById'), 'ended');
check('an unknown one has ended', $scripted([$err($X::KIND_NOT_FOUND)], 'findById'), 'ended');
check('a backend error is not an end', $scripted([$err($X::KIND_SERVER)], 'findById'), 'error');
check('nor is an answer about something else', $scripted([['id' => 8, 'status' => 'CLOSED']], 'findById'), 'error');
check('a refused close of a running session is an error', $scripted([$err($X::KIND_CONFLICT), ['id' => 7, 'status' => 'READY']], 'close'), 'error');
check('a refused close of an ended one is done', $scripted([$err($X::KIND_CONFLICT), ['id' => 7, 'status' => 'CLOSED']], 'close'), 'ended');
check('a close that failed on the server is an error', $scripted([$err($X::KIND_SERVER)], 'close'), 'error');

// ---------------------------------------------------------- what the panel shows
$s = new RemoteSession(['conversation_id' => 0, 'status' => RemoteSession::STATUS_ACTIVE]);
$s->applyRemoteRow(['status' => 'APPROVED', 'delivery' => 'official', 'customer_ip' => '198.51.100.70']);
check('the listing\'s delivery is kept', $s->delivery, 'official');
check('the official session\'s admitted address is kept', $s->customer_ip, '198.51.100.70');
check('nothing is said while the firewall opened', $s->toState()['warning'], '');
$s->applyRemoteRow(['status' => 'APPROVED', 'firewall_refused' => true]);
check('a refused firewall is said', $s->toState()['warning'] !== '', true);
$s->applyRemoteRow(['status' => 'APPROVED', 'firewall_refused' => false]);
check('  and taken back once it opens', $s->toState()['warning'], '');
check('the panel shows the address while it runs', $s->toState()['customer_ip'], '198.51.100.70');
check('the panel knows it is the official app', $s->toState()['is_official'], true);
$s->applyRemoteRow(['customer_ip' => 'not an address']);
check('an address that is not one is ignored', $s->customer_ip, '198.51.100.70');
$s->applyRemoteRow(['customer_ip' => null]);
check('a listing without an address does not blank it', $s->customer_ip, '198.51.100.70');
$s->markClosed();
check('a closed session shows no address as unlocked', $s->toState()['customer_ip'], '');
check('a closed session is not shown as official', $s->toState()['is_official'], false);

$p = new RemoteSession(['conversation_id' => 0, 'status' => RemoteSession::STATUS_ACTIVE]);
$p->applyRemoteRow(['status' => 'APPROVED', 'delivery' => 'portable', 'customer_ip' => '198.51.100.71']);
check('another delivery\'s polled address is not taken for an unlocked one', $p->customer_ip, null);

if (!in_array('--test-instance', $argv, true) || parse_url((string) config('app.url'), PHP_URL_HOST) === 'helpdesk.gesoft.ro') {
    echo "\nstopping before anything is written: pass --test-instance, and never on production\n";
    exit($fail ? 1 : 0);
}

$chatClass = '\Modules\GesoftLiveChat\Entities\ChatSession';
if (!class_exists($chatClass) || !Schema::hasColumn('gesoft_live_chat_sessions', 'ip_observed')) {
    echo "\nthe chat module, or its ip_observed migration, is missing here\n";
    exit(1);
}

$template = Conversation::where('state', Conversation::STATE_PUBLISHED)->orderBy('id', 'desc')->first();
$user = App\User::where('role', App\User::ROLE_ADMIN)->first();
if (!$template || !$user) {
    echo "\nno conversation or admin to work with\n";
    exit(1);
}
auth()->login($user);

$conversation = $template->replicate();
$conversation->subject = 'official test '.date('c');
$conversation->status = Conversation::STATUS_ACTIVE;
$conversation->state = Conversation::STATE_PUBLISHED;
$conversation->save();

try {
    // -------------------------------------------------- which visitor address
    $address = function () use ($conversation) {
        return call_protected('visitorAddress', $conversation)[0];
    };
    check('no chat session: nothing to unlock', $address(), null);

    // A chat continued from a connected application: the address is the
    // partner's word for it, never unlocked.
    list($app_session) = $chatClass::reopen($conversation, '203.0.113.5', null);
    check('an application-reported address is not observed', (bool) $app_session->fresh()->ip_observed, false);
    check('and is not unlocked', $address(), null);

    // The visitor's own browser reports in: now it is.
    $app_session->seen('198.51.100.72');
    check('a poll records the address it came from', $app_session->fresh()->ip, '198.51.100.72');
    check('as observed', (bool) $app_session->fresh()->ip_observed, true);
    check('which can be unlocked', $address(), '198.51.100.72');

    // The visitor moved networks: the newest poll wins.
    $app_session->seen('198.51.100.73');
    check('a visitor who changed networks is unlocked where they are', $address(), '198.51.100.73');

    // A website chat opened from the browser is observed from the start.
    list($site) = $chatClass::open($conversation, '198.51.100.74', 'ro', true);
    check('a website chat\'s address is observed from the start', (bool) $site->fresh()->ip_observed, true);

    $site->seen('2001:db8::7');
    check('an IPv6 visitor is not unlocked', $address(), null);

    $chatClass::where('conversation_id', $conversation->id)->update(['last_seen_at' => now()->subMinutes(20)]);
    check('a visitor not seen for a quarter of an hour is not here', $address(), null);

    // A departed tab handed back to a visitor by an application: the address
    // it held before no longer counts, with or without a new one.
    $chatClass::where('conversation_id', $conversation->id)->delete();
    list($tab) = $chatClass::open($conversation, '198.51.100.77', 'ro', true);
    $tab->left_at = now();
    $tab->save();
    list($back) = $chatClass::reopen($conversation, '203.0.113.6', null);
    check('reopen reuses the departed tab', $back->id, $tab->id);
    check('and takes the application\'s address, unobserved', [$back->fresh()->ip, (bool) $back->fresh()->ip_observed], ['203.0.113.6', false]);
    $back->left_at = now();
    $back->save();
    list($again) = $chatClass::reopen($conversation, null, null);
    check('reopen without an address clears it', [$again->fresh()->ip, (bool) $again->fresh()->ip_observed], [null, false]);
    check('so nothing is unlocked before the visitor polls', $address(), null);

    // A poll that comes with a token the tab no longer holds writes nothing.
    $stale = $chatClass::find($again->id);
    $stale->token_hash = 'not-the-current-token';
    $stale->seen('198.51.100.78');
    check('a poll with a replaced token does not mark an address observed', (bool) $again->fresh()->ip_observed, false);

    // ------------------------------------------- the endpoint's own refusals
    $admit = function () use ($conversation) {
        $r = (new GesoftRemoteSupportController())->admitChatIp(new Illuminate\Http\Request(), $conversation->id);

        return $r->getData(true)['status'];
    };
    config(['gesoftremotesupport.official_delivery' => false]);
    check('the endpoint refuses while the official app is not offered', $admit(), 'error');
    config(['gesoftremotesupport.official_delivery' => true]);
    check('the endpoint refuses without an open official session', $admit(), 'error');
    $row = RemoteSession::forConversation($conversation->id);
    $row->fill(['status' => RemoteSession::STATUS_ACTIVE, 'helpdesk_session_id' => 999999, 'code' => 'TEST', 'delivery' => 'portable']);
    $row->save();
    check('the endpoint refuses for another delivery', $admit(), 'error');
    RemoteSession::where('conversation_id', $conversation->id)->update(['delivery' => 'official']);
    if (!$conversation->isChat()) {
        check('the endpoint refuses on a conversation that is not a chat', $admit(), 'error');
    }
    RemoteSession::where('conversation_id', $conversation->id)->delete();

    // ---------------------------------------------------------- the backend
    $client = new HelpdeskClient();
    if (!$client->isConfigured()) {
        echo "\nthe module is not configured: skipping the backend checks\n";
    } else {
        $made = $client->createSession(RemoteSession::hostnameMarker($conversation).' official test', 'official');
        try {
            $client->approve($made['id']);
            $reply = $client->admitCustomer($made['id'], '198.51.100.75');
            check('the backend admits an address for an official session', $reply['admitted'], true);
            $row = $client->findById($made['id']);
            check('and lists it as the session\'s address', $row['customer_ip'] ?? null, '198.51.100.75');
            check('with the official delivery', $row['delivery'] ?? null, 'official');
            try {
                $client->admitCustomer($made['id'], '2001:db8::8');
                check('an IPv6 address is refused', 'admitted', 'refused');
            } catch (Modules\GesoftRemoteSupport\Exceptions\HelpdeskException $e) {
                check('an IPv6 address is refused', $e->httpStatus(), 400);
            }
        } finally {
            $client->close($made['id']);
        }
        try {
            $client->admitCustomer($made['id'], '198.51.100.76');
            check('a closed session admits nothing', 'admitted', 'refused');
        } catch (Modules\GesoftRemoteSupport\Exceptions\HelpdeskException $e) {
            check('a closed session admits nothing', $e->httpStatus(), 404);
        }
    }
} finally {
    $chatClass::where('conversation_id', $conversation->id)->delete();
    RemoteSession::where('conversation_id', $conversation->id)->delete();
    $conversation->delete();
}

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
