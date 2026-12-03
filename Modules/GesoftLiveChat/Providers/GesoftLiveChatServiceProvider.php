<?php

namespace Modules\GesoftLiveChat\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\GesoftLiveChat\Entities\ChatReceipt;
use Modules\GesoftLiveChat\Support\OfflineReply;
use Modules\GesoftLiveChat\Support\Origin;
use Modules\GesoftLiveChat\Support\Presence;
use Modules\GesoftLiveChat\Support\Receipts;

if (!defined('GESOFT_LIVE_CHAT_MODULE')) {
    define('GESOFT_LIVE_CHAT_MODULE', 'gesoftlivechat');
}

/**
 * Turns on FreeScout's own chat machinery by registering a channel, and adds
 * what core does not have.
 *
 * FreeScout 1.8.239 already contains the operator half of live chat — the
 * Chats folder, Chat Mode, the chat list, the realtime refresh and the audio
 * notification, and the rule that a chat conversation is never answered by
 * email. All of it is inert, gated behind one call:
 *
 *     Helper::isChatModeAvailable() === count(CustomerChannel::getChannels())
 *     CustomerChannel::getChannels() === Eventy::filter('channels.list', [])
 *
 * So a module that answers `channels.list` switches the whole of it on. On top
 * of that this module carries the visitor's bubble and its endpoints, the
 * agent-side indicators, presence, blocking, and translations.
 *
 * See `docs/live-chat-core-contract.md` for what this depends on and what
 * breaks if an upgrade moves it.
 */
class GesoftLiveChatServiceProvider extends ServiceProvider
{
    protected $defer = false;

    public function boot()
    {
        $this->registerConfig();
        $this->registerViews();
        $this->registerTranslations();
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->hooks();
        $this->registerCommands();
    }

    public function register()
    {
        //
    }

    /**
     * Everything this module adds to FreeScout, all through documented
     * extension points. No core file is touched.
     */
    public function hooks()
    {
        $channel = (int) config('gesoftlivechat.channel');

        // The switch. Core only ever counts what comes back — nothing iterates
        // it — so the entry is the bare code, and `channel.name` below is what
        // actually decides how it reads on screen.
        \Eventy::addFilter('channels.list', function ($channels) use ($channel) {
            $channels[] = $channel;

            return $channels;
        });

        // How the channel is named wherever core prints one: the customer
        // profile tag, and the conversation's own channel label in Chat Mode.
        \Eventy::addFilter('channel.name', function ($name, $code) use ($channel) {
            return (int) $code === $channel ? __('Web Chat') : $name;
        }, 20, 2);

        // Where an agent's reply to a chat conversation comes out.
        //
        // Core refuses to email a chat conversation and hands the reply here
        // instead (`Listeners/SendReplyToCustomer.php`). The bubble reads
        // replies from the database, so this only records that one arrived.
        //
        // Note the arrival is not immediate: core schedules this through the
        // queue with `Conversation::UNDO_TIMOUT` (15 s) of delay, so the log
        // line lands about fifteen seconds after the agent presses send, and
        // only if a queue worker is running.
        \Eventy::addAction('chat_conversation.send_reply', function ($conversation, $replies, $customer) {
            // Newest first. `Conversation::getThreads()` orders by `created_at`
            // descending, so the reply that was just sent is the *first*
            // element, not the last — taking the last one hands you the
            // customer's opening message and looks plausible while being
            // wrong. Measured on the F2A instance before this was fixed.
            $newest = null;
            foreach ($replies as $reply) {
                $newest = $reply;
                break;
            }

            \Log::info('GesoftLiveChat: agent reply ready for delivery', [
                'conversation_id' => $conversation->id ?? null,
                'thread_id'       => $newest->id ?? null,
                'customer_id'     => $customer->id ?? null,
                'replies'         => is_countable($replies) ? count($replies) : null,
                'at'              => now()->toRfc3339String(),
            ]);

            // A chat opened from an application while nobody was there: the
            // reply also goes by email when the customer has left the
            // application by the time it is sent. See Support/OfflineReply.
            self::emailOfflineReply($conversation, $replies, $customer);
        }, 20, 3);

        // When an agent starts remote support from a chat, put the link in the
        // chat, in the language the visitor's bubble speaks. Without this the
        // agent has a link in a sidebar and a customer who cannot see sidebars.
        //
        // Chat conversations only. On an email conversation this would post a
        // reply, which means sending mail, and that is a decision belonging to
        // whoever wants it rather than a side effect of installing a chat
        // module.
        \Eventy::addAction('gesoft.remote_support.started', function ($conversation, $session, $user) {
            if (!$conversation || !$conversation->isChat()) {
                return;
            }

            $url = method_exists($session, 'customerUrl') ? $session->customerUrl() : null;
            if (!$url) {
                \Log::warning('GesoftLiveChat: remote support started with no customer link', [
                    'conversation_id' => $conversation->id,
                ]);

                return;
            }

            $lang = \Modules\GesoftLiveChat\Entities\ChatSession::langFor($conversation);

            // Plain text, the same shape the visitor's own messages take, so
            // the bubble renders it with the code path already in use rather
            // than a second one that has to be kept safe separately.
            // The official RustDesk client is downloaded, or already installed,
            // and its ID is read out to the agent: nothing reports it for them.
            $body = (isset($session->delivery) && $session->delivery === 'official'
                ? __('To let us connect to your computer, open this link, download RustDesk (or press "I already have RustDesk installed"), then tell us the ID RustDesk shows:', [], $lang)
                : __('To let us connect to your computer, open this link and run the tool it gives you:', [], $lang))
                .' '.$url;

            \App\Thread::createExtended(
                [
                    'type'               => \App\Thread::TYPE_MESSAGE,
                    'body'               => htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    'state'              => \App\Thread::STATE_PUBLISHED,
                    'created_by_user_id' => $user->id ?? null,
                ],
                $conversation,
                $conversation->customer
            );

            \Log::info('GesoftLiveChat: remote support link posted into the chat', [
                'conversation_id' => $conversation->id,
                'session'         => $session->helpdesk_session_id ?? null,
            ]);
        }, 20, 3);

        // The customer ran the tool. Say so in the chat, so the agent sees it
        // wherever they are and the customer sees that we noticed — they have
        // just done something and been met with silence otherwise.
        \Eventy::addAction('gesoft.remote_support.ready', function ($conversation, $session) {
            if (!$conversation || !$conversation->isChat()) {
                return;
            }

            $lang = \Modules\GesoftLiveChat\Entities\ChatSession::langFor($conversation);
            $body = __('Thank you — we can see your computer now. Please leave the support window open.', [], $lang);

            \App\Thread::createExtended(
                [
                    'type'               => \App\Thread::TYPE_MESSAGE,
                    'body'               => htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    'state'              => \App\Thread::STATE_PUBLISHED,
                    'created_by_user_id' => $session->started_by_user_id ?? null,
                ],
                $conversation,
                $conversation->customer
            );

            \Log::info('GesoftLiveChat: remote client reported an ID', [
                'conversation_id' => $conversation->id,
                'remote_id'       => $session->remote_id ?? null,
            ]);
        }, 20, 2);

        // "Are you still there?" and "Block visitor…" in the conversation's
        // More Actions menu, on chat conversations only — the hook fires on
        // every conversation, and neither means anything on an email one.
        //
        // On an email conversation, "Switch to chat" instead, and only on one
        // an application user owns: an offline message left before
        // application chats stayed chats, which the customer has since opened
        // from their history in the application. See AgentController@toChat.
        \Eventy::addAction('conversation.append_action_buttons', function ($conversation, $mailbox) {
            if (!$conversation) {
                return;
            }

            if (!$conversation->isChat()) {
                if ($conversation->type == \App\Conversation::TYPE_EMAIL
                    && $conversation->state == \App\Conversation::STATE_PUBLISHED
                    && auth()->user() && auth()->user()->can('update', $conversation)
                    && \Modules\GesoftLiveChat\Entities\AppConversation::linkedToCustomer($conversation)
                ) {
                    echo \View::make('gesoftlivechat::partials/to_chat', [
                        'conversation' => $conversation,
                    ])->render();
                }

                return;
            }

            echo \View::make('gesoftlivechat::partials/chat_actions', [
                'conversation' => $conversation,
            ])->render();
        }, 30, 2);

        // "End chat" in the conversation's toolbar, beside Reply and Note, on
        // an open chat. The status menu closes a chat too, but nobody looks
        // for "end this chat" under a menu that reads "Active".
        \Eventy::addAction('conversation.action_buttons', function ($conversation, $mailbox) {
            if (!$conversation || !$conversation->isChat()
                || $conversation->state != \App\Conversation::STATE_PUBLISHED
                || !in_array(\Modules\GesoftLiveChat\Support\History::mainStatus($conversation->status), [\Modules\GesoftLiveChat\Support\History::ACTIVE, \Modules\GesoftLiveChat\Support\History::PENDING], true)
                || !auth()->user() || !auth()->user()->can('update', $conversation)
            ) {
                return;
            }

            echo \View::make('gesoftlivechat::partials/chat_end', [
                'conversation' => $conversation,
            ])->render();
        }, 30, 2);

        // Two things at the head of a chat conversation's messages, on chat
        // conversations only.
        //
        // The mark that turns the page around in Chat Mode: operator.css reads
        // it to show the newest message at the bottom, and operator.js to move
        // the reply editor under the messages. Never on a printed page.
        //
        // "The customer is typing…", rendered hidden; operator.js shows it and
        // writes its words in the agent's language. It also anchors the
        // three-second beat, which carries receipts as well, so it is rendered
        // when either is on. With the page turned around it sits last on
        // screen, just above the editor.
        \Eventy::addAction('conversation.before_threads', function ($conversation) {
            if (!$conversation || !$conversation->isChat()) {
                return;
            }

            if (config('gesoftlivechat.newest_at_bottom') && $conversation->isInChatMode() && !\Helper::isPrint()) {
                echo \View::make('gesoftlivechat::partials/layout')->render();
            }

            if (config('gesoftlivechat.typing') || config('gesoftlivechat.receipts')) {
                echo \View::make('gesoftlivechat::partials/typing', [
                    'conversation' => $conversation,
                ])->render();
            }
        }, 20, 1);

        // Receipts under an agent's chat replies: sent, delivered, seen — the
        // newest seen one with the time. Drawn from what the server knows when
        // the page is rendered; operator.js keeps them current from the beat.
        //
        // The same line carries the time the message was written, which Chat
        // Mode shows inside each message's bubble. One action for both, so a
        // message has one line under it and not two.
        \Eventy::addAction('thread.meta', function ($thread, $loop = null, $threads = null, $conversation = null) {
            if (!$conversation || !$conversation->isChat()
                || !in_array($thread->type, [\App\Thread::TYPE_CUSTOMER, \App\Thread::TYPE_MESSAGE, \App\Thread::TYPE_NOTE])
                || $thread->state != \App\Thread::STATE_PUBLISHED
            ) {
                return;
            }

            if (!config('gesoftlivechat.receipts') || $thread->type != \App\Thread::TYPE_MESSAGE) {
                echo \View::make('gesoftlivechat::partials/stamp', ['thread' => $thread, 'receipt' => null])->render();

                return;
            }

            $receipt = ChatReceipt::remembered($conversation->id);
            $state = Receipts::state($thread->id, $receipt->visitor_delivered_id, $receipt->visitor_seen_id);

            $label = $state === Receipts::SEEN ? __('Seen')
                : ($state === Receipts::DELIVERED ? __('Delivered') : __('Sent'));

            if ($state === Receipts::SEEN && $receipt->visitor_seen_at && $threads instanceof \Illuminate\Support\Collection) {
                $replies = $threads->where('type', \App\Thread::TYPE_MESSAGE)->pluck('id')->all();
                if (Receipts::newestSeen($replies, $receipt->visitor_seen_id) == $thread->id) {
                    $label = __('Seen at :time', ['time' => \App\User::dateFormat($receipt->visitor_seen_at, 'H:i')]);
                }
            }

            echo \View::make('gesoftlivechat::partials/stamp', [
                'thread'  => $thread,
                'receipt' => ['state' => $state, 'label' => $label],
            ])->render();
        }, 20, 4);

        // Manage → Blocked chat visitors and Connected applications, for
        // administrators, next to core's own management pages.
        \Eventy::addAction('menu.manage.append', function () {
            $user = auth()->user();
            if (!$user || !$user->isAdmin()) {
                return;
            }

            echo '<li><a href="'.e(route('gesoftlivechat.agent.blocks')).'">'.e(__('Blocked chat visitors')).'</a></li>';
            echo '<li><a href="'.e(route('gesoftlivechat.apps')).'">'.e(__('Connected applications')).'</a></li>';
        });

        // The agent-side indicator. Core never puts a count on its own Chats
        // link and only subscribes to the chat realtime channel when the chat
        // list is already on screen, so an agent reading a ticket cannot tell
        // that somebody is waiting. These two files add that and patch nothing.
        // Signed out on purpose: the bubble this agent offered leaves the site
        // now, not when their heartbeat runs out, and is not offered again by
        // their next sign-in.
        \Event::listen(\Illuminate\Auth\Events\Logout::class, function ($event) {
            if ($event->user) {
                \Modules\GesoftLiveChat\Entities\AgentPresence::withdrawSiteBubble($event->user->id);
            }
        });

        \Eventy::addFilter('javascripts', function ($javascripts) {
            $javascripts[] = \Module::getPublicPath(GESOFT_LIVE_CHAT_MODULE).'/js/operator.js';

            return $javascripts;
        });

        \Eventy::addFilter('stylesheets', function ($styles) {
            $styles[] = \Module::getPublicPath(GESOFT_LIVE_CHAT_MODULE).'/css/operator.css';

            return $styles;
        });

        // The idle sweep. Core exposes its schedule as a filter, so a module
        // can add work to the same cron the rest of FreeScout runs on rather
        // than needing one of its own.
        \Eventy::addFilter('schedule', function ($schedule) {
            $schedule->command('gesoftlivechat:sweep-chats')
                ->everyMinute()
                ->withoutOverlapping()
                ->runInBackground();

            return $schedule;
        });

        // One announcement per chat message, not two. `operator.js` already
        // raises an alert that opens the chat; core would also file every
        // customer line under the bell, where a chat of twenty lines becomes
        // twenty entries to clear. Laravel asks before sending any
        // notification, and a listener that answers false cancels it.
        //
        // Only the bell and its realtime copy. Email to agents is a separate
        // job and is left as it is: it is how an agent who is not signed in
        // finds out at all.
        \Event::listen(\Illuminate\Notifications\Events\NotificationSending::class, function ($event) {
            if (self::isChatMessageForTheBell($event->notification ?? null)) {
                return false;
            }
        });

        // Mark a message form conversation as the form's while core creates
        // it. This filter runs inside Thread::createExtended() before the save
        // and before the event that decides on an auto-reply; nothing else
        // tells the form's email conversations from any other.
        \Eventy::addFilter('conversation.created_by_customer', function ($conversation, $thread = null, $customer = null) {
            if (Origin::$offlineForm && $conversation && method_exists($conversation, 'setMeta')) {
                $conversation->setMeta(Origin::META_KEY, Origin::OFFLINE_FORM);
            }

            return $conversation;
        }, 20, 3);

        // No auto-reply to anything that came in through the bubble. The
        // address was typed by whoever filled in the form, so an auto-reply
        // would be the helpdesk emailing any address a stranger chooses — the
        // relay that Live Helper Chat's "send me the transcript" is. Off on
        // production's mailbox today; this keeps it so if auto-replies are
        // switched on.
        \Eventy::addFilter('autoreply.should_send', function ($send, $conversation = null) use ($channel) {
            return Origin::isFromWidget($conversation, $channel) ? false : $send;
        }, 20, 2);

        // One email per wait, and none while the agent is at their desk.
        // FreeScout emails an agent about every customer message in a
        // conversation assigned to them; on the test instance that was thirty
        // emails from eight chats.
        \Eventy::addFilter('subscription.filter_out', function ($filter_out, $subscription = null, $thread = null) {
            return $filter_out ? true : self::isChatLineNotWorthAnEmail($subscription, $thread);
        }, 20, 3);

        // What the lines this module writes into a chat say: the visitor ended
        // it, left, came back, or was blocked. Core words its own line items
        // and leaves any other action type blank.
        \Eventy::addFilter('thread.action_text', function ($did_this, $thread) {
            $text = self::lineText($thread);

            return $text !== null ? $text : $did_this;
        }, 20, 2);

        // Whose name the visitor's own lines carry: the customer's. Core only
        // names a person for line items an agent made and would print
        // "System". A block is an agent's act and keeps the agent's name.
        \Eventy::addFilter('thread.action_person', function ($person, $thread) {
            if (!self::isVisitorLine($thread)) {
                return $person;
            }

            $customer = $thread->customer_cached ?? null;

            return $customer ? $customer->getFullName(true) : $person;
        }, 20, 2);
    }

    /**
     * The wording of this module's line items, or null for anything else.
     */
    public static function lineText($thread)
    {
        if (!$thread || (int) ($thread->type ?? 0) !== \App\Thread::TYPE_LINEITEM) {
            return null;
        }

        switch ((int) ($thread->action_type ?? 0)) {
            case Presence::ACTION_ENDED:
                return __(':person ended the chat');
            case Presence::ACTION_LEFT:
                return __(':person left the chat');
            case Presence::ACTION_RETURNED:
                return __(':person came back to the chat');
            case Presence::ACTION_BLOCKED:
                return __(':person blocked this visitor');
            case Presence::ACTION_AGENT_ENDED:
                return __(':person ended the chat');
            case Presence::ACTION_CONTINUED_FROM:
                return __(':person wrote this from their history, under conversation #:number', ['number' => self::lineRef($thread)]);
            case Presence::ACTION_CONTINUED_IN:
                return __(':person replied to this from their history; the message is in conversation #:number', ['number' => self::lineRef($thread)]);
        }

        return null;
    }

    /** The other conversation's number on a continuation line, as digits only. */
    protected static function lineRef($thread)
    {
        $meta = method_exists($thread, 'getMeta') ? $thread->getMeta(Presence::META_REF) : null;

        return (string) (int) $meta;
    }

    /** A line that records something the visitor did, rather than an agent. */
    public static function isVisitorLine($thread)
    {
        return self::lineText($thread) !== null
            && in_array((int) $thread->action_type, [
                Presence::ACTION_ENDED,
                Presence::ACTION_LEFT,
                Presence::ACTION_RETURNED,
                Presence::ACTION_CONTINUED_FROM,
                Presence::ACTION_CONTINUED_IN,
            ], true);
    }

    /**
     * A visitor's chat message the subscriber should not be notified about:
     * they have FreeScout open, or the visitor already had an unanswered
     * message before this one. Anything that is not a visitor's chat message
     * is left to core.
     *
     * The bell and the browser push for these are cancelled anyway (see
     * isChatMessageForTheBell), so in practice this decides the email.
     */
    public static function isChatLineNotWorthAnEmail($subscription, $thread)
    {
        if (!$subscription || !$thread || (int) ($thread->type ?? 0) !== \App\Thread::TYPE_CUSTOMER) {
            return false;
        }

        $conversation = $thread->conversation ?? null;
        if (!$conversation || !$conversation->isChat()) {
            return false;
        }

        $last_answer = (int) \App\Thread::where('conversation_id', $conversation->id)
            ->where('type', \App\Thread::TYPE_MESSAGE)
            ->where('state', \App\Thread::STATE_PUBLISHED)
            ->max('id');

        $already_waiting = \App\Thread::where('conversation_id', $conversation->id)
            ->where('type', \App\Thread::TYPE_CUSTOMER)
            ->where('state', \App\Thread::STATE_PUBLISHED)
            ->where('id', '>', $last_answer)
            ->where('id', '<', $thread->id)
            ->exists();

        return !Presence::emailAgentAbout(
            \Modules\GesoftLiveChat\Entities\AgentPresence::isPresent($subscription->user_id),
            $already_waiting
        );
    }

    /**
     * Email an agent's reply in a chat opened while nobody was available, if
     * the customer is no longer in the application to read it there.
     *
     * Through core's own job, the one an email conversation's reply goes
     * through, so the message looks, threads and is logged like any other
     * reply from this mailbox. "Gone" is the same judgement the operator's
     * "the visitor left" line uses (`gone_after`), with two minutes standing
     * in when that is switched off — off there means "never write the line",
     * not "nobody ever leaves", and here it would mean never emailing at all.
     */
    public static function emailOfflineReply($conversation, $replies, $customer)
    {
        if (!($conversation instanceof \App\Conversation) || !$conversation->isChat()
            || $conversation->getMeta(OfflineReply::META) === null
        ) {
            return;
        }

        $customer = $customer ?: $conversation->customer;
        $email = $customer ? $customer->getMainEmail() : null;

        $gone_after = (int) config('gesoftlivechat.gone_after');
        $gone_after = $gone_after > 0 ? $gone_after : 120;

        $states = \Modules\GesoftLiveChat\Entities\ChatSession::where('conversation_id', $conversation->id)
            ->whereNull('ended_at')
            ->get()
            ->map(function ($session) use ($gone_after) {
                return $session->state($gone_after);
            })
            ->all();

        if (!OfflineReply::shouldEmail(true, (bool) $email, $states)) {
            return;
        }

        // Nothing to send unless the newest of them is an agent's message:
        // the action also fires when there is nothing new for the customer.
        $newest = null;
        foreach ($replies as $reply) {
            $newest = $reply;
            break;
        }
        if (!$newest || (int) $newest->type !== \App\Thread::TYPE_MESSAGE) {
            return;
        }

        \App\Jobs\SendReplyToCustomer::dispatch($conversation, $replies, $customer)
            ->onQueue('emails');

        \Log::info('GesoftLiveChat: reply in an offline chat emailed, the customer had left', [
            'conversation_id' => $conversation->id,
            'thread_id'       => $newest->id,
        ]);
    }

    /**
     * A bell notification for something a customer wrote in a chat.
     *
     * Agent replies, notes and assignments in a chat still reach the bell: the
     * in-page alert does not announce those, so cancelling them would leave
     * them announced nowhere.
     */
    public static function isChatMessageForTheBell($notification)
    {
        if (!($notification instanceof \App\Notifications\WebsiteNotification)
            && !($notification instanceof \App\Notifications\BroadcastNotification)
        ) {
            return false;
        }

        $conversation = $notification->conversation ?? null;
        $thread = $notification->thread ?? null;

        return $conversation && $thread
            && $conversation->isChat()
            && (int) $thread->type === \App\Thread::TYPE_CUSTOMER;
    }

    /**
     * The development-only conversation maker.
     *
     * Registered behind an explicit configuration flag rather than behind
     * `app()->environment()`: a FreeScout instance runs as `production` even
     * when it is a test box, so an environment gate would hide the tool
     * exactly where it is wanted. It is an artisan command, so no route
     * reaches it in any case.
     */
    protected function registerCommands()
    {
        if (!$this->app->runningInConsole()) {
            return;
        }

        // The sweep runs in production; it is the module working, not a tool.
        // The identity check is read-only and is wanted exactly where the data
        // is real, so it is not behind `dev_tools` either.
        $this->commands([
            \Modules\GesoftLiveChat\Console\SweepChats::class,
            \Modules\GesoftLiveChat\Console\CheckIdentities::class,
        ]);

        if (!config('gesoftlivechat.dev_tools')) {
            return;
        }

        $this->commands([
            \Modules\GesoftLiveChat\Console\MakeChatConversation::class,
        ]);
    }

    public function registerViews()
    {
        $view_path = resource_path('views/modules/gesoftlivechat');
        $source = __DIR__.'/../Resources/views';

        $this->publishes([$source => $view_path], 'views');

        $this->loadViewsFrom(array_merge(array_map(function ($path) {
            return $path.'/modules/gesoftlivechat';
        }, \Config::get('view.paths')), [$source]), 'gesoftlivechat');
    }

    /**
     * The agent-facing words, in FreeScout's own translation format: a JSON
     * file per language, used whenever the agent's interface is in that
     * language. What the visitor reads is translated in the bubble itself and,
     * for messages written into a chat, in the visitor's language.
     */
    public function registerTranslations()
    {
        $this->loadJsonTranslationsFrom(__DIR__.'/../Resources/lang');
    }

    protected function registerConfig()
    {
        $this->publishes([
            __DIR__.'/../Config/config.php' => config_path('gesoftlivechat.php'),
        ], 'config');

        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'gesoftlivechat');
    }

    public function provides()
    {
        return [];
    }
}
