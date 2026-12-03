<?php
/**
 * A chat opened from an application while nobody was available, checked
 * without booting Laravel.
 *
 * Run it directly:  php Modules/GesoftLiveChat/Tests/offline-reply.php
 *
 * What is decided here: which chats are marked, what the panel promises while
 * the first answer is awaited, and when an agent's reply also goes by email.
 * The last one matters most — an email for every line of a live chat would
 * bury the customer, and no email when they have gone would leave the answer
 * where they cannot see it.
 */

require __DIR__.'/../Support/Presence.php';
require __DIR__.'/../Support/OfflineReply.php';

use Modules\GesoftLiveChat\Support\OfflineReply;
use Modules\GesoftLiveChat\Support\Presence;

$pass = 0; $fail = 0;
function check($label, $got, $want) {
    global $pass, $fail;
    if ($got === $want) { $pass++; printf("  ok    %-62s %s\n", $label, var_export($got, true)); }
    else { $fail++; printf("  FAIL  %-62s got: %s  wanted: %s\n", $label, var_export($got, true), var_export($want, true)); }
}

echo "GesoftLiveChat — chats opened while nobody was available\n\n";

// Which chats are marked.
check('application chat, nobody available: marked', OfflineReply::shouldMark(true, false), true);
check('application chat, an agent available: not marked', OfflineReply::shouldMark(true, true), false);
check('a visitor from the site is never marked here', OfflineReply::shouldMark(false, false), false);

// What the panel says.
check('marked, no answer yet, address known: email promise', OfflineReply::notice(true, false, true), OfflineReply::NOTICE_EMAIL);
check('marked, no answer yet, no address: history promise', OfflineReply::notice(true, false, false), OfflineReply::NOTICE_HISTORY);
check('marked, an agent has answered: nothing', OfflineReply::notice(true, true, true), null);
check('not marked: nothing', OfflineReply::notice(false, false, true), null);
check('the two keys differ', OfflineReply::NOTICE_EMAIL !== OfflineReply::NOTICE_HISTORY, true);

// When a reply also goes by email.
check('customer still in the application: chat only', OfflineReply::shouldEmail(true, true, [Presence::HERE]), false);
check('one tab here, one gone: still here, chat only', OfflineReply::shouldEmail(true, true, [Presence::LEFT, Presence::HERE]), false);
check('every tab gone: email', OfflineReply::shouldEmail(true, true, [Presence::LEFT, Presence::LEFT]), true);
check('ended on purpose: email', OfflineReply::shouldEmail(true, true, [Presence::ENDED]), true);
check('no live session at all: email', OfflineReply::shouldEmail(true, true, []), true);
check('gone, but no address: no email', OfflineReply::shouldEmail(true, false, [Presence::LEFT]), false);
check('gone, but the chat was not marked: no email', OfflineReply::shouldEmail(false, true, [Presence::LEFT]), false);

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail ? 1 : 0);
