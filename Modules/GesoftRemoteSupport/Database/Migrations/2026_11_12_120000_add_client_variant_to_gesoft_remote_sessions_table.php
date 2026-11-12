<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which build of the client claimed the session, and which earlier helpdesk
 * session reported the same installation.
 *
 * The Microsoft Store build stays installed and sends a random identifier of
 * its installation with its claim (helpdesk-rust docs/store-client.md). The
 * service keeps the identifier to itself and hands the operator listing only
 * `client_variant` ("store", or null for the portable client) and
 * `same_instance_as`, the id of the latest earlier session that reported the
 * same installation. Both are kept here as the poll reads them.
 *
 * The identifier is self-reported: "probably the same computer" and nothing
 * more. It never stands in for the customer's Accept.
 */
class AddClientVariantToGesoftRemoteSessionsTable extends Migration
{
    public function up()
    {
        Schema::table('gesoft_remote_sessions', function (Blueprint $table) {
            $table->string('client_variant', 20)->nullable()->after('registration');
            $table->unsignedInteger('same_instance_as')->nullable()->after('client_variant');
        });
    }

    public function down()
    {
        Schema::table('gesoft_remote_sessions', function (Blueprint $table) {
            $table->dropColumn(['client_variant', 'same_instance_as']);
        });
    }
}
