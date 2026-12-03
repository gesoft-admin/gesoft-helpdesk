<?php

namespace Modules\GesoftLiveChat\Support;

/**
 * A chat somebody signed in to an application opened while nobody was there
 * to answer it.
 *
 * It used to become an email conversation, answered by email — the same as a
 * stranger's "leave a message" form. That threw away what the application had
 * already given us: we know who this is, and they may well still be sitting in
 * the application when an agent arrives. As an email conversation it could not
 * be picked up as a chat; the agent could only write back by mail.
 *
 * So it is a chat like any other, marked as opened while nobody was available,
 * and the mark changes exactly two things:
 *
 *   - what the panel says while nobody has answered: not "somebody will be
 *     with you shortly", which is not true, and not "leave us a message", which
 *     they just did — but that the answer will come here, and by email if they
 *     have gone by then;
 *   - an agent's reply is **also emailed** when, by the time it is sent, the
 *     customer is no longer in the application. While they are there, it is a
 *     chat and nothing goes by mail: a live conversation that sent an email
 *     for every line would bury them.
 *
 * Chats opened while somebody was available are not marked, and their replies
 * are never emailed, as before. The decisions are plain functions so they can
 * be tested without Laravel (`Tests/offline-reply.php`).
 */
class OfflineReply
{
    /** The conversation meta key holding the mark: when it was set. */
    const META = 'gesoftlivechat_offline';

    /** What the panel is told, depending on whether email is possible. */
    const NOTICE_EMAIL   = 'offline_reply';
    const NOTICE_HISTORY = 'offline_history';

    /**
     * Whether a new application chat should carry the mark.
     */
    public static function shouldMark($from_app, $anyone_available)
    {
        return (bool) $from_app && !$anyone_available;
    }

    /**
     * What the panel says while the marked chat waits for its first answer:
     * nothing once an agent has written, otherwise which promise can be kept.
     */
    public static function notice($marked, $agent_replied, $has_email)
    {
        if (!$marked || $agent_replied) {
            return null;
        }

        return $has_email ? self::NOTICE_EMAIL : self::NOTICE_HISTORY;
    }

    /**
     * Whether an agent's reply should also go by email.
     *
     * `$states` are the `Presence` states of the conversation's live sessions.
     * One session still here means the customer is in the application and
     * will see the reply where they are; none — every tab gone quiet, ended,
     * or no session at all — means the panel is closed and only mail reaches
     * them.
     */
    public static function shouldEmail($marked, $has_email, array $states)
    {
        if (!$marked || !$has_email) {
            return false;
        }

        return !in_array(Presence::HERE, $states, true);
    }
}
