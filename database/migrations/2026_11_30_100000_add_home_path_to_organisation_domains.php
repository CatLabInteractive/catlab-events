<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * A secondary domain can send its front page to another path than the
 * front page of the canonical domain (CanonicalDomain middleware): the old
 * ticket shop address goes to a series page, not to the CMS home page.
 */
class AddHomePathToOrganisationDomains extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('organisation_domains', function (Blueprint $table) {

            $table->string('home_path', 255)->nullable()->after('is_canonical');

        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('organisation_domains', function (Blueprint $table) {
            $table->dropColumn('home_path');
        });
    }
}
