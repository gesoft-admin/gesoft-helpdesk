<?php

namespace Modules\GesoftLiveChat\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use App\Conversation;
use App\Thread;
use Modules\GesoftLiveChat\Entities\AppConversation;
use Modules\GesoftLiveChat\Entities\AppIdentity;
use Modules\GesoftLiveChat\Entities\AppSession;
use Modules\GesoftLiveChat\Entities\AssertionId;
use Modules\GesoftLiveChat\Entities\ChatSession;
use Modules\GesoftLiveChat\Entities\ConnectedApp;
use Modules\GesoftLiveChat\Entities\ErrorReport;
use Modules\GesoftLiveChat\Support\Apps;
use Modules\GesoftLiveChat\Support\Assertion;
use Modules\GesoftLiveChat\Support\Diagnostic;
use Modules\GesoftLiveChat\Support\History;
use Modules\GesoftLiveChat\Support\Message;
use Modules\GesoftLiveChat\Support\Presence;

/**
 * Chat for somebody an application has already signed in.
 *
 * Two callers, and they are not the same kind of caller at all:
 *
 * `session` is the application's **server**, proving itself with a shared
 * secret over a call a browser never makes. It is the only place identity is
 * ever established. Everything it is told about who the person is arrives on
 * that authenticated call and nowhere else — which is the whole point of the
 * design, because the alternative is a browser saying who it is, and a browser
 * saying who it is is a browser saying who it would like to be.
 *
 * `resume` is that person's **browser**, inside the embedded chat page,
 * holding the short-lived token its own server was given. It answers one
 * question: the chat you are already in, if you are in one. It cannot name a
 * conversation, cannot ask about a customer, and cannot reach anything an
 * ordinary visitor's token cannot.
 *
 * No branch here looks anybody up by an email address. See `AppIdentity`.
 */
class AppController extends Controller
{
    const LOG_PREFIX = 'GesoftLiveChat';

    /**
     * Mint a browser's permission to chat as an application user.
     *
     * Server to server: `Authorization: Bearer <the application's token>`, and
     * a JSON body naming the provider and that application's own id for the
     * person. Nothing in the answer describes the customer — the caller
     * already knows who they asked about, and the browser downstream is not
     * entitled to a FreeScout id.
     */
    public function session(Request $request)
    {
        $register = $this->register();
        $provider = (string) $request->input('provider', '');

        $app = Apps::authenticate($register, $provider, $this->bearer($request));

        if (!$app) {
            // One answer for an unregistered application and for a wrong
            // secret. Which of the two it was is not the caller's business,
            // and saying would let a caller enumerate the register.
            return $this->fail('unauthorized', 401);
        }

        $provider = Apps::provider($provider);
        $external_id = Apps::externalId($request->input('external_user_id'));

        if ($external_id === null) {
            return $this->fail('invalid_identity', 422);
        }

        list($customer, $identity, $created) = AppIdentity::resolve(
            $provider,
            $external_id,
            $this->name($request),
            $this->email($request)
        );

        $customer->addChannel($this->channel(), 'customer-'.$customer->id);

        $ttl = (int) config('gesoftlivechat.app_session_ttl');
        list(, $token) = AppSession::open($identity, $ttl, $this->clientIp($request), $this->route($request));

        AppSession::sweepExpired();

        if ($created) {
            \Log::info(self::LOG_PREFIX.': application identity registered', [
                'provider'    => $provider,
                'customer_id' => $customer->id,
            ]);
        }

        return response()->json([
            'status'     => 'success',
            'token'      => $token,
            'expires_in' => max(60, $ttl),
        ]);
    }

    /**
     * Mint a browser's permission from a signed assertion, for an application
     * connected with a key.
     *
     * The same permission `session` mints, reached the other way round: the
     * application's server never calls us — it may have no route to us at all —
     * but signs a short JWT that its page hands to the embedded chat, and the
     * chat brings here. See `Support/Assertion.php` for what a token must be.
     *
     * Every refusal is the same 401, whatever failed: the reason is logged for
     * whoever is connecting an application, and is nobody else's business.
     */
    public function assertion(Request $request)
    {
        $result = $this->checkAssertion($request->input('assertion'), $this->register());

        if (!$result) {
            return $this->fail('unauthorized', 401);
        }

        $claims = $result['claims'];

        list($customer, $identity, $created) = AppIdentity::resolve(
            $claims['iss'],
            $claims['sub'],
            $this->cleanName($claims['name'] ?? ''),
            $this->cleanEmail($claims['email'] ?? '')
        );

        $customer->addChannel($this->channel(), 'customer-'.$customer->id);

        // The address this request came from is the person's own browser, not
        // an application's server, so it is the one an agent would block.
        $ttl = (int) config('gesoftlivechat.app_session_ttl');
        list(, $token) = AppSession::open($identity, $ttl, $request->ip(), $this->cleanRoute($claims['route'] ?? ''));

        AppSession::sweepExpired();

        if ($created) {
            \Log::info(self::LOG_PREFIX.': application identity registered', [
                'provider'    => $claims['iss'],
                'customer_id' => $customer->id,
            ]);
        }

        return response()->json([
            'status'     => 'success',
            'token'      => $token,
            'expires_in' => max(60, $ttl),
        ]);
    }

    /**
     * The chat this identity is already in, for the embedded page.
     *
     * Answers with a per-conversation session token when there is an open
     * chat, and with nothing when there is not — in which case the first
     * message the person writes opens one, through `start`.
     *
     * A fresh session token each time rather than the old one: only a hash of
     * a token is stored, so the old one cannot be given back. Presence is
     * judged per conversation rather than per session precisely so that the
     * tabs this leaves behind cannot make a conversation look abandoned while
     * somebody is sitting in front of it (`Console/SweepChats.php`).
     */
    public function resume(Request $request)
    {
        $session = $this->appSession($request);

        if (!$session) {
            return $this->fail('unauthorized', 401);
        }

        $identity = $session->identity();
        $customer = $identity ? $identity->customer : null;

        if (!$customer) {
            return $this->fail('unauthorized', 401);
        }

        // Whether a message left outside our hours could be answered by email
        // at all: the application is the one that knows the address. Panels
        // no longer need it -- a first message is a chat either way, and the
        // helpdesk says which promise it can keep (Support/OfflineReply) -- but
        // one loaded before that change still reads it.
        $answerable = (bool) $customer->getMainEmail();

        $conversation = $identity->openConversation();
        $unread = $this->unread($identity);

        if (!$conversation) {
            return response()->json([
                'status'  => 'success',
                'chat'    => null,
                'offline' => $answerable,
            ] + $unread);
        }

        list(, $token) = ChatSession::reopen($conversation, $session->ip, null);

        return response()->json([
            'status'  => 'success',
            'offline' => $answerable,
        ] + $unread + [
            'chat'    => [
                'token' => $token,
                'conversation_id' => $conversation->id,
                // From the beginning: the panel is being opened on a page that
                // has just loaded and has nothing on it, so what the person
                // needs is the conversation, not the part of it that happened
                // since a pointer the browser no longer has.
                'since' => 0,
            ],
        ]);
    }

    /**
     * How much this person has not read — and nothing else.
     *
     * Server to server, like `session`, and for a reason worth stating: the
     * application's own button has to be able to carry a badge on a page where
     * the panel was never opened, and minting a permission for that would be
     * handing out a credential to draw a number. This mints nothing, writes
     * nothing and returns two integers.
     *
     * An identity nothing has ever heard of is not an error either: it is a
     * person who has never written to us, and the honest answer is zero.
     */
    public function unreadCount(Request $request)
    {
        $register = $this->register();
        $provider = (string) $request->input('provider', '');

        $app = $this->authenticateServer($request, $register);

        if (!$app) {
            return $this->fail('unauthorized', 401);
        }

        $external_id = Apps::externalId($request->input('external_user_id'));

        if ($external_id === null) {
            return $this->fail('invalid_identity', 422);
        }

        $identity = AppIdentity::where('provider', Apps::provider($provider))
            ->where('external_id', $external_id)
            ->first();

        if (!$identity || !$identity->customer) {
            return response()->json([
                'status'  => 'success',
                'unread'  => ['conversations' => 0, 'messages' => 0],
                'history' => false,
            ]);
        }

        return response()->json(['status' => 'success'] + $this->unread($identity));
    }

    /**
     * This identity's conversations, newest activity first.
     *
     * Only what a customer may be told: a subject, when it last moved, what to
     * call its state, and how many answers they have not read. Never the
     * assignee, never a note, never a custom field, never another customer's
     * address — none of which is in the answer at all rather than being
     * filtered out of it downstream.
     *
     * Reading this list marks nothing read. Somebody glancing at a row has not
     * read the answer inside it, and the badge would be lying by the time they
     * looked away.
     */
    public function history(Request $request)
    {
        if (!config('gesoftlivechat.history')) {
            abort(404);
        }

        $session = $this->appSession($request);
        $identity = $session ? $session->identity() : null;

        if (!$identity || !$identity->customer) {
            return $this->fail('unauthorized', 401);
        }

        $limit = (int) config('gesoftlivechat.history_limit') ?: 20;

        // Read once, use twice. The page shows the newest few; the badge counts
        // all of them, and asking the database a second time for rows already
        // in hand is how a list that is fast with three conversations stops
        // being fast with sixty.
        list($links, $conversations) = $this->owned($identity);
        $unread = AppConversation::unreadCounts($links);

        $page = $conversations->sortByDesc(function ($conversation) {
            return $conversation->last_reply_at ? $conversation->last_reply_at->getTimestamp() : 0;
        })->take($limit)->values();

        $current = (int) $identity->conversation_id;

        $items = [];
        foreach ($page as $conversation) {
            $items[] = [
                'id'      => $conversation->id,
                'subject' => mb_substr((string) $conversation->getSubject(), 0, 160),
                'status'  => History::statusKey($conversation->status),
                'at'      => $conversation->last_reply_at ? $conversation->last_reply_at->toIso8601String() : null,
                'unread'  => (int) ($unread[$conversation->id] ?? 0),
                // Whether this is the chat they are in now, so the panel can
                // say so rather than making them work it out from the date.
                'current' => $conversation->id === $current,
                // Whether writing into it is still possible. Deliberately not
                // called "open": a *closed* conversation can be replied to, and
                // that is the whole point of a history.
                'can_reply' => History::canReply($conversation->status, $conversation->state),
            ];
        }

        return response()->json([
            'status'        => 'success',
            'conversations' => $items,
            // True when there is more than the page shows, so the panel can say
            // so rather than quietly pretending this is everything.
            'more'          => $conversations->count() > $page->count(),
            'unread'        => History::totals($unread),
            'history'       => $links->isNotEmpty(),
        ]);
    }

    /**
     * One conversation of this identity's, with the messages a customer may
     * read.
     *
     * The same answer for a conversation that is somebody else's and for one
     * that does not exist. Telling the two apart would turn this into a way of
     * finding out which ids are real, and the panel has no use for the
     * difference.
     */
    public function conversation(Request $request)
    {
        if (!config('gesoftlivechat.history')) {
            abort(404);
        }

        $session = $this->appSession($request);
        $identity = $session ? $session->identity() : null;

        if (!$identity || !$identity->customer) {
            return $this->fail('unauthorized', 401);
        }

        $link = AppConversation::owned($identity, $request->input('conversation_id'));

        if (!$link) {
            return $this->fail('not_found', 404);
        }

        $conversation = $link->conversation;
        $threads = AppConversation::visibleThreads($conversation->id)->get();

        $messages = [];
        foreach ($threads as $thread) {
            $agent = (int) $thread->type === History::AGENT_TYPE;
            $messages[] = [
                'id'     => $thread->id,
                'from'   => $agent ? 'agent' : 'visitor',
                // First name only, exactly as the live chat does: enough to
                // know who is talking, nothing an agent would rather keep.
                'author' => $agent && $thread->created_by_user_cached ? $thread->created_by_user_cached->first_name : null,
                'body'   => Message::text($thread->body),
                'at'     => $thread->created_at ? $thread->created_at->toIso8601String() : null,
            ];
        }

        return response()->json([
            'status'  => 'success',
            'id'      => $conversation->id,
            'subject' => mb_substr((string) $conversation->getSubject(), 0, 160),
            'status_key' => History::statusKey($conversation->status),
            'can_reply' => History::canReply($conversation->status, $conversation->state),
            'current' => (int) $identity->conversation_id === (int) $conversation->id,
            'messages' => $messages,
        ]);
    }

    /**
     * Write into a conversation from the history, reopening it if it was
     * closed.
     *
     * The reopening is core's, not ours. `Thread::createExtended` has read
     * "reply from customer makes conversation active" since long before this
     * module existed: it moves the status, moves the conversation out of the
     * Closed folder, updates the counters and tells every listener. Doing any
     * of that here as well would be a second opinion about a rule that already
     * has one.
     *
     * What is ours is the refusal. Core's mail path will not let a reply
     * revive a conversation an agent marked spam, and neither will this; a
     * deleted one is the same. `History::canReply` is that rule.
     *
     * On the way out the conversation becomes this person's current chat and
     * gets a session token, so the panel carries straight on in live chat
     * rather than making them find it again.
     *
     * Not every closed conversation is reopened. While this person has another
     * chat open, the message goes into that one; closed longer ago than
     * `reopen_days`, it starts a new one. `History::replyGoes` has the rule and
     * `continueElsewhere` does the moving.
     */
    public function reply(Request $request)
    {
        if (!config('gesoftlivechat.history')) {
            abort(404);
        }

        $lang = Presence::lang($request->input('lang'), (string) config('gesoftlivechat.visitor_lang', 'ro'));

        $session = $this->appSession($request);
        $identity = $session ? $session->identity() : null;

        if (!$identity || !$identity->customer) {
            return $this->fail('unauthorized', 401);
        }

        $link = AppConversation::owned($identity, $request->input('conversation_id'));

        if (!$link) {
            return $this->fail('not_found', 404);
        }

        $conversation = $link->conversation;

        if (!History::canReply($conversation->status, $conversation->state)) {
            return $this->fail('closed', 409);
        }

        $body = Message::store($request->input('message'));

        if ($body === null) {
            return $this->fail('empty', 400);
        }

        $open = $identity->openConversation();
        $closed_at = $conversation->closed_at ?: ($conversation->last_reply_at ?: $conversation->updated_at);

        $goes = History::replyGoes(
            $conversation->status,
            $closed_at ? $closed_at->getTimestamp() : null,
            time(),
            config('gesoftlivechat.reopen_days'),
            $open && (int) $open->id !== (int) $conversation->id
        );

        if ($goes !== History::REPLY_HERE) {
            return $this->continueElsewhere($request, $session, $identity, $link, $goes);
        }

        $thread = Thread::createExtended(
            [
                'type'  => Thread::TYPE_CUSTOMER,
                'body'  => $body,
                'state' => Thread::STATE_PUBLISHED,
            ],
            $conversation,
            $identity->customer
        );

        if (!$thread) {
            return $this->fail('unavailable', 503);
        }

        // Their own message is not something they have to read, so the pointer
        // moves past everything already written. Anything an agent says next
        // is unread again.
        $link->sawUpTo(PHP_INT_MAX);

        $identity->takeConversation($conversation->id);
        list(, $token) = ChatSession::reopen($conversation->fresh(), $session->ip, $lang);

        \Log::info(self::LOG_PREFIX.': conversation continued from the history', [
            'conversation_id' => $conversation->id,
            'provider'        => $identity->provider,
        ]);

        return response()->json([
            'status' => 'success',
            'chat'   => ['token' => $token, 'since' => 0],
            'id'     => $thread->id ?? 0,
            'conversation_id' => $conversation->id,
        ]);
    }

    /**
     * A message from the history that goes somewhere other than where it was
     * written: the chat this person has open, or a new one.
     *
     * Opening or joining a chat is `start`'s job, blocks and limits included,
     * so it is asked to do it — and refusals come back exactly as `start` gives
     * them. What is added here is the trail: a line in each conversation naming
     * the other, so an agent reading either one can follow it.
     *
     * The answer says `moved`, so the panel knows the conversation on screen is
     * no longer the one the message is in.
     */
    protected function continueElsewhere(Request $request, AppSession $session, AppIdentity $identity, AppConversation $link, $goes)
    {
        $from = $link->conversation;

        $response = app(ChatController::class)->startForApp($request, $session);
        $payload = json_decode($response->getContent(), true);

        if (!is_array($payload) || ($payload['status'] ?? '') !== 'success') {
            return $response;
        }

        $identity->refresh();
        $to = $identity->conversation_id ? Conversation::find($identity->conversation_id) : null;

        if ($to && (int) $to->id !== (int) $from->id) {
            $this->continuationLine($to, Presence::ACTION_CONTINUED_FROM, $from);
            $this->continuationLine($from, Presence::ACTION_CONTINUED_IN, $to);
        }

        // They had the old one open and wrote under it, so they have read it.
        $link->sawUpTo(PHP_INT_MAX);

        \Log::info(self::LOG_PREFIX.': history reply moved to another conversation', [
            'from'     => $from->id,
            'to'       => $to ? $to->id : null,
            'goes'     => $goes,
            'provider' => $identity->provider,
        ]);

        return response()->json([
            'status'          => 'success',
            'chat'            => ['token' => $payload['token'] ?? '', 'since' => 0],
            'id'              => $payload['id'] ?? 0,
            'moved'           => $goes,
            'conversation_id' => $to ? $to->id : 0,
        ]);
    }

    /**
     * A line in `$conversation` naming `$other` by its number, in the
     * customer's name: they wrote the message that made it.
     */
    protected function continuationLine(Conversation $conversation, $action, Conversation $other)
    {
        Thread::create($conversation, Thread::TYPE_LINEITEM, '', [
            'user_id'                => $conversation->user_id,
            'action_type'            => $action,
            'source_via'             => Thread::PERSON_CUSTOMER,
            'source_type'            => Thread::SOURCE_TYPE_WEB,
            'customer_id'            => $conversation->customer_id,
            'created_by_customer_id' => $conversation->customer_id,
            'meta'                   => [Presence::META_REF => (int) $other->number],
        ]);
    }

    /**
     * This person has read a conversation up to a message.
     *
     * Called when the panel has actually drawn the messages, never when it has
     * merely listed the conversation. Forward only.
     */
    public function seen(Request $request)
    {
        if (!config('gesoftlivechat.history')) {
            abort(404);
        }

        $session = $this->appSession($request);
        $identity = $session ? $session->identity() : null;

        if (!$identity || !$identity->customer) {
            return $this->fail('unauthorized', 401);
        }

        $link = AppConversation::owned($identity, $request->input('conversation_id'));

        if (!$link) {
            return $this->fail('not_found', 404);
        }

        $link->sawUpTo($request->input('seen'));

        return response()->json(['status' => 'success'] + $this->unread($identity));
    }

    /**
     * A diagnostic report from an application's server.
     *
     * Server to server, on the same secret and the same boundary as `session`:
     * a browser never calls this, never sees the report and never had the
     * chance to write one. What arrives is what the application's own error
     * handler assembled out of its own internals, about an incident it had
     * already logged before anybody clicked anything.
     *
     * Two things happen, and the customer sees exactly one of them. In the
     * conversation there is a line saying a report was sent, with the incident
     * on it, which is the part the person who pressed the button needs: proof
     * that the thing they did had an effect, and a number to quote. Beside it
     * is an internal note -- an agent's to read, invisible in `app/history`,
     * `app/conversation` and the chat poll alike -- linking to the file.
     *
     * Which conversation is 2C's question, answered 2C's way: the chat this
     * identity is already in, if it is still open, and otherwise a new one. A
     * closed conversation stays closed. A report about today's fault is not a
     * reason to reopen a ticket somebody finished last month, and the customer
     * can still reopen it themselves by replying to it, which is a decision
     * rather than a side effect.
     */
    public function errorReport(Request $request)
    {
        if (!config('gesoftlivechat.error_reports')) {
            abort(404);
        }

        $register = $this->register();
        $app = $this->authenticateServer($request, $register);

        if (!$app) {
            return $this->fail('unauthorized', 401);
        }

        $provider = Apps::provider($request->input('provider'));
        $external_id = Apps::externalId($request->input('external_user_id'));

        if ($external_id === null) {
            return $this->fail('invalid_identity', 422);
        }

        // The schema, before anything else is touched. A body that is not a
        // diagnostic report is refused here rather than stored and puzzled over
        // later, and refusing it costs no row, no file and no conversation.
        $report = Diagnostic::accept($request->input('report'));

        if ($report === null) {
            return $this->fail('invalid_report', 422);
        }

        $incident = $report['incident_id'];
        $bytes = Diagnostic::render($report);
        $max = (int) config('gesoftlivechat.diagnostic_max_bytes');

        if ($max > 0 && strlen($bytes) > $max) {
            return $this->fail('too_large', 413);
        }

        // Already reported. Answered before the identity is even resolved: a
        // retry must be cheap, and must not be able to create anything.
        if ($existing = ErrorReport::existing($provider, $incident)) {
            return $this->reported($existing, false);
        }

        list($customer, $identity) = AppIdentity::resolve(
            $provider,
            $external_id,
            $this->name($request),
            $this->email($request)
        );

        $customer->addChannel($this->channel(), 'customer-'.$customer->id);

        if ($this->tooManyReports($identity)) {
            return $this->fail('too_many', 429);
        }

        try {
            list($record, $created) = \DB::transaction(function () use ($provider, $incident, $identity, $customer, $report) {
                return $this->file($provider, $incident, $identity, $customer, $report);
            });
        } catch (\Throwable $e) {
            // `Throwable` and not `Exception`: a type error in here is still a
            // report that did not get filed, and answering it with a stack
            // trace would be this endpoint doing the very thing the feature
            // exists to stop.
            //
            // The file is written inside the transaction, so a rollback leaves
            // bytes with no row pointing at them. Nothing would ever look at
            // them again, so they go now.
            ErrorReport::discard($provider, $incident);

            \Log::error(self::LOG_PREFIX.': error report could not be filed', [
                'provider' => $provider,
                'incident' => $incident,
                'error'    => $e->getMessage(),
                'where'    => $e->getFile().':'.$e->getLine(),
            ]);

            return $this->fail('unavailable', 503);
        }

        if ($created) {
            \Log::info(self::LOG_PREFIX.': error report filed', [
                'provider'        => $provider,
                'incident'        => $incident,
                'conversation_id' => $record->conversation_id,
                'bytes'           => $record->size,
            ]);
        }

        return $this->reported($record, $created);
    }

    // ------------------------------------------------------------- internals

    /**
     * File one report: the row, the conversation, the two threads, the file.
     *
     * Runs inside a transaction, and the first thing it does is claim the
     * incident. That order is the whole idempotency story. A second call for
     * the same incident blocks on the unique index rather than racing through a
     * read that says "nothing yet", and when the first commits the second is
     * told no and hands back the finished row -- one conversation, one message,
     * one note, one file, however many times the button was pressed.
     */
    protected function file($provider, $incident, AppIdentity $identity, $customer, array $report)
    {
        list($record, $created) = ErrorReport::claim($provider, $incident, $identity, null);

        if (!$created) {
            return [$record, false];
        }

        $lang = (string) config('gesoftlivechat.visitor_lang', 'ro');
        $said = Message::store(__('Diagnostic report sent — incident :id', ['id' => $incident], $lang));

        $conversation = $identity->openConversation();

        if ($conversation) {
            Thread::createExtended(
                [
                    'type'  => Thread::TYPE_CUSTOMER,
                    'body'  => $said,
                    'state' => Thread::STATE_PUBLISHED,
                ],
                $conversation,
                $customer
            );
        } else {
            $mailbox = $this->mailbox();

            if (!$mailbox) {
                throw new \RuntimeException('no mailbox to file an error report in');
            }

            $result = Conversation::create(
                [
                    'type'        => Conversation::TYPE_CHAT,
                    'subject'     => __('Error report — incident :id', ['id' => $incident], $lang),
                    'mailbox_id'  => $mailbox->id,
                    'source_via'  => Conversation::PERSON_CUSTOMER,
                    'source_type' => Conversation::SOURCE_TYPE_WEB,
                    'state'       => Conversation::STATE_PUBLISHED,
                    'channel'     => $this->channel(),
                ],
                [[
                    'type'  => Thread::TYPE_CUSTOMER,
                    'body'  => $said,
                    'state' => Thread::STATE_PUBLISHED,
                ]],
                $customer
            );

            if (!$result) {
                throw new \RuntimeException('conversation could not be created for an error report');
            }

            $conversation = $result['conversation'];

            // The same two lines a chat opened from an application gets. Core
            // has already placed the conversation and counted it; all that is
            // left is to make sure it reads as waiting for us rather than as
            // something already dealt with.
            if (!in_array($conversation->status, [Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING])) {
                $conversation->status = Conversation::STATUS_ACTIVE;
                $conversation->save();
            }

        }

        // Their own report is not something they have to read. The pointer goes
        // past everything already written, exactly as it does when they send a
        // message by hand -- and the panel is about to open on this
        // conversation anyway, so leaving a badge on it would be telling
        // somebody about the screen in front of them.
        $link = $identity->takeConversation($conversation->id);
        $link->sawUpTo(PHP_INT_MAX);

        $record->conversation_id = $conversation->id;
        $record->save();
        $record->store($report);

        // The operator's half. Written with `Thread::create` rather than
        // `createExtended`, which refuses a note without a user id and would
        // announce `UserAddedNote` for a user that does not exist: no agent
        // wrote this, the customer's application did.
        $note = Thread::create($conversation, Thread::TYPE_NOTE, $this->noteBody($record, $report), [
            'source_via'             => Thread::PERSON_CUSTOMER,
            'source_type'            => Thread::SOURCE_TYPE_WEB,
            'customer_id'            => $customer->id,
            'created_by_customer_id' => $customer->id,
        ]);

        $record->thread_id = $note ? $note->id : null;
        $record->save();

        return [$record, true];
    }

    /**
     * What the agent reads in the note.
     *
     * A headline they can act on without opening anything -- what broke, where,
     * and the incident to quote back -- and a link to the rest. Everything in it
     * comes from the report, which has already been held to the schema, and is
     * escaped again here anyway: it is about to become HTML in an agent's
     * browser, and "it was validated upstream" is not a reason to hand a
     * template a raw string.
     */
    protected function noteBody(ErrorReport $record, array $report)
    {
        $lang = (string) config('gesoftlivechat.visitor_lang', 'ro');
        $e = function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };

        $where = trim(($report['method'] ?? '').' '.($report['path'] ?? ''));
        $what = isset($report['exception']['class']) ? $report['exception']['class'] : '';

        $lines = [
            '<b>'.$e(__('Diagnostic report', [], $lang)).' — '.$e($record->incident_id).'</b>',
        ];

        $facts = array_filter([
            $report['application'] ?? '',
            isset($report['status']) ? 'HTTP '.$report['status'] : '',
            $where,
            $what,
        ]);

        if ($facts) {
            $lines[] = $e(implode(' · ', $facts));
        }

        $lines[] = '<a href="'.$e(route('gesoftlivechat.agent.diagnostic', ['id' => $record->id])).'">'
            .$e($record->filename()).'</a>'
            .' ('.$e(\Helper::humanFileSize($record->size)).')';

        if (!empty($report['truncated'])) {
            $lines[] = $e(__('The report was shortened to fit the size limit.', [], $lang));
        }

        return implode('<br>', $lines);
    }

    /**
     * The answer for a report that exists, whether or not this call made it.
     *
     * Identical either way apart from `created`, which is there for the
     * application's log rather than for its behaviour: a retry that is told
     * "already done" should carry on exactly as the first call would have.
     */
    protected function reported(ErrorReport $record, $created)
    {
        return response()->json([
            'status'          => 'success',
            'incident_id'     => $record->incident_id,
            'conversation_id' => $record->conversation_id ? (int) $record->conversation_id : null,
            'created'         => (bool) $created,
        ]);
    }

    /**
     * How many reports one identity may file, and how quickly.
     *
     * A page in an error loop is the thing this stops -- the person is real,
     * authenticated and pressing a real button, and none of that makes a
     * hundred reports about the same broken screen useful. Counted per identity
     * for the reason the chat's limits are: an office shares an address.
     *
     * It is its own budget. Reaching it must not, and does not, stop the person
     * from chatting about the very fault they were trying to report.
     */
    protected function tooManyReports(AppIdentity $identity)
    {
        $max = (int) config('gesoftlivechat.error_report_limit');

        if ($max <= 0) {
            return false;
        }

        $minutes = max(1, (int) config('gesoftlivechat.error_report_window'));
        $limiter = app(\Illuminate\Cache\RateLimiter::class);
        $key = 'gesoftlivechat:errorreport:'.sha1($identity->provider."\0".$identity->external_id);

        if ($limiter->tooManyAttempts($key, $max, $minutes)) {
            return true;
        }

        $limiter->hit($key, $minutes);

        return false;
    }

    /**
     * How much this identity has not read, across everything they own.
     *
     * Cheap enough for every bootstrap: the rows are this identity's alone and
     * the messages are counted in one query. It is what lets the application's
     * own button carry a badge before the panel has been opened at all.
     */
    protected function unread(AppIdentity $identity)
    {
        list($links, ) = $this->owned($identity);

        return [
            'unread'  => History::totals(AppConversation::unreadCounts($links)),
            'history' => $links->isNotEmpty(),
        ];
    }

    /**
     * This identity's conversations: the mapping rows, and the conversations
     * themselves, in two queries whatever the number of them.
     *
     * Returns `[$links, $conversations]`, both already filtered to what this
     * person may actually be shown — the mapping is the boundary, and the
     * customer still has to match, because an agent moving a conversation to
     * somebody else takes it out of this history.
     */
    protected function owned(AppIdentity $identity)
    {
        if (!config('gesoftlivechat.history')) {
            return [collect(), collect()];
        }

        $links = AppConversation::where('identity_id', $identity->id)->get();

        if ($links->isEmpty()) {
            return [$links, collect()];
        }

        $conversations = Conversation::whereIn('id', $links->pluck('conversation_id')->all())
            ->where('customer_id', $identity->customer_id)
            ->get()
            ->filter(function ($conversation) {
                return History::isVisible($conversation->status, $conversation->state);
            })
            ->keyBy('id');

        $links = $links->filter(function ($link) use ($conversations) {
            return $conversations->has($link->conversation_id);
        })->values();

        return [$links, $conversations->values()];
    }

    /** The registered applications, as `Support/Apps.php` will have them. */
    protected function register()
    {
        return ConnectedApp::register();
    }

    /**
     * The application session a token names, or null. Shared with
     * `ChatController::start`, which accepts the same credential.
     */
    public function appSession(Request $request)
    {
        $token = $request->input('app_token', $request->input('token'));

        if ($token === null) {
            $raw = json_decode((string) $request->getContent(), true);
            $token = is_array($raw) ? ($raw['app_token'] ?? ($raw['token'] ?? null)) : null;
        }

        return AppSession::findByToken($token, $this->register());
    }

    /**
     * The application calling server to server, or null.
     *
     * Its shared secret, if it was configured with one; otherwise an assertion
     * in the same header, about the very person the call names. A key-only
     * application cannot use an assertion for one person to ask about another.
     */
    protected function authenticateServer(Request $request, $register)
    {
        $provider = (string) $request->input('provider', '');
        $bearer = $this->bearer($request);

        $app = Apps::authenticate($register, $provider, $bearer);
        if ($app) {
            return $app;
        }

        if (substr_count($bearer, '.') !== 2) {
            return null;
        }

        $result = $this->checkAssertion($bearer, $register);

        if (!$result
            || $result['claims']['iss'] !== Apps::provider($provider)
            || $result['claims']['sub'] !== Apps::externalId($request->input('external_user_id'))) {
            return null;
        }

        return $result['app'];
    }

    /**
     * A verified, unspent assertion — `Assertion::verify`'s answer — or null.
     * Spends it.
     */
    protected function checkAssertion($token, $register)
    {
        $result = Assertion::verify($token, $register, $this->audience(), time());

        if (isset($result['error'])) {
            \Log::info(self::LOG_PREFIX.': assertion refused', ['reason' => $result['error']]);

            return null;
        }

        $claims = $result['claims'];

        if (!AssertionId::spend($claims['iss'], $claims['jti'], $claims['exp'])) {
            \Log::info(self::LOG_PREFIX.': assertion refused', ['reason' => 'replayed', 'provider' => $claims['iss']]);

            return null;
        }

        ConnectedApp::touchUsed($claims['iss']);

        return $result;
    }

    /**
     * What an assertion's `aud` must say: this helpdesk's own address, the one
     * an application is told when it is connected.
     */
    public static function audience()
    {
        return rtrim((string) config('app.url'), '/');
    }

    /**
     * The shared secret, from the one header it may arrive in.
     *
     * Not a query parameter and not a form field: those end up in access logs
     * and in browser history, and this secret belongs to a server.
     */
    protected function bearer(Request $request)
    {
        $header = (string) $request->headers->get('Authorization');

        return preg_match('/^Bearer\s+(\S+)$/i', $header, $m) ? $m[1] : '';
    }

    protected function name(Request $request)
    {
        return $this->cleanName($request->input('name', ''));
    }

    protected function cleanName($name)
    {
        $name = trim(strip_tags(is_string($name) ? $name : ''));

        return mb_substr($name, 0, 40);
    }

    protected function email(Request $request)
    {
        return $this->cleanEmail($request->input('email', ''));
    }

    protected function cleanEmail($email)
    {
        $email = trim(is_string($email) ? $email : '');

        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 191) : null;
    }

    /**
     * The address of the person at the screen, as their own application
     * reported it — not the address this request came from, which is the
     * application's server.
     *
     * Recorded for the same reason a visitor's is: it is what an agent can
     * block. It is as trustworthy as the application that sent it, which is
     * the application whose users these are.
     */
    protected function clientIp(Request $request)
    {
        return filter_var((string) $request->input('client_ip', ''), FILTER_VALIDATE_IP) ?: null;
    }

    /**
     * Which screen of the application the person was on, or null.
     *
     * The only context this phase carries, and it is checked rather than
     * stored as it arrives: it goes into the database and into a log line, so
     * it holds what a route is made of and nothing that would end a quoted
     * string or a line.
     */
    protected function route(Request $request)
    {
        return $this->cleanRoute($request->input('route', ''));
    }

    protected function cleanRoute($route)
    {
        $route = trim(is_string($route) ? $route : '');

        return $route !== '' && preg_match('~^[A-Za-z0-9/_.-]{1,191}$~', $route) ? $route : null;
    }

    /**
     * The mailbox chats belong to.
     *
     * The same answer the chat itself uses, and reached the same way: the
     * configured mailbox if there is one, otherwise the first. A report has to
     * land where the chat about it would, or an agent would have two places to
     * look for one conversation.
     */
    protected function mailbox()
    {
        $id = config('gesoftlivechat.mailbox_id');

        return $id ? \App\Mailbox::find($id) : \App\Mailbox::orderBy('id')->first();
    }

    protected function channel()
    {
        return (int) config('gesoftlivechat.channel');
    }

    protected function fail($code, $status)
    {
        return response()->json(['status' => 'error', 'code' => $code], $status);
    }
}
