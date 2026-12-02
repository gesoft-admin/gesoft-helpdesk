<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the operator chose to deliver the client, and — for the official
 * RustDesk client — the customer address the backend admitted.
 *
 * The official client never reports to helpdesk-rust, so the panel cannot
 * show an ID for it; what it can show is which address the session holds open
 * in our RustDesk server's firewall, as the backend's listing reports it.
 */
class AddOfficialToGesoftRemoteSessionsTable extends Migration
{
    public function up()
    {
        Schema::table('gesoft_remote_sessions', function (Blueprint $table) {
            $table->string('delivery', 20)->nullable()->after('same_instance_as');
            $table->string('customer_ip', 45)->nullable()->after('delivery');
        });
    }

    public function down()
    {
        Schema::table('gesoft_remote_sessions', function (Blueprint $table) {
            $table->dropColumn(['delivery', 'customer_ip']);
        });
    }
}
