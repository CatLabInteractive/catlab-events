<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Free text that replaces the computed price line on the event page,
 * e.g. "Quizzen vanaf €2 per speler". Column only: existing rows stay empty.
 */
class AddPriceTeaserToEvents extends Migration
{
    public function up()
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('price_teaser')->nullable();
        });
    }

    public function down()
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('price_teaser');
        });
    }
}
