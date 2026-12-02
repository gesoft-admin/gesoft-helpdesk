<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a chat session's `ip` is the address this server saw the visitor's
 * own browser connect from.
 *
 * Website chats are: the bubble talks to FreeScout directly. A chat continued
 * from a connected application is not: its address is whatever the partner's
 * server put in `client_ip`, carried over on reopen. Remote Support admits a
 * chat visitor's address into our RustDesk server's firewall, and must only
 * ever admit one this server observed. Existing rows have no known source and
 * start as not observed; the visitor's next poll records the address afresh.
 */
class AddIpObservedToGesoftLiveChatSessions extends Migration
{
    public function up()
    {
        Schema::table('gesoft_live_chat_sessions', function (Blueprint $table) {
            $table->boolean('ip_observed')->default(false)->after('ip');
        });
    }

    public function down()
    {
        Schema::table('gesoft_live_chat_sessions', function (Blueprint $table) {
            $table->dropColumn('ip_observed');
        });
    }
}
