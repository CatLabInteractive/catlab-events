<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * The analytics identity (Matomo visitor and source, Google, Meta and Reddit
 * cookies) of the browser that made the order, kept until the order is
 * reported to the trackers (App\Services\TrackingOrigin): the payment often
 * ends in another browser than the one the buyer started in.
 */
class AddTrackingOriginToOrders extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('orders', function (Blueprint $table) {

            $table->text('tracking_origin')->nullable()->after('tracker_sent');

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
            $table->dropColumn('tracking_origin');
        });
    }
}
