<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * The Matomo visitor and source of the browser that made the order, kept
 * until the order is reported to Matomo (App\Services\MatomoOrigin): the
 * payment often ends in another browser than the one the buyer started in.
 */
class AddMatomoOriginToOrders extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('orders', function (Blueprint $table) {

            $table->text('matomo_origin')->nullable()->after('tracker_sent');

        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('matomo_origin');
        });
    }
}
