<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a place can be written to besides its mobile (App\Services\Crm\ProspectContacts): the website Google Maps
     * lists for it and the email found on that website. has_menu is what the sales person saw on its Google Maps
     * page: photos of the menu to build a trial menu from, or none, so the offer asks for one.
     */
    public function up(): void
    {
        Schema::table('crm_prospects', function (Blueprint $t) {
            $t->string('website', 255)->nullable();
            $t->string('email', 150)->nullable();
            $t->boolean('has_menu')->nullable();
            $t->timestamp('website_checked_at')->nullable();   // Google was asked for the website
            $t->timestamp('email_checked_at')->nullable();     // the website was read for an email
        });
    }

    public function down(): void
    {
        Schema::table('crm_prospects', function (Blueprint $t) {
            $t->dropColumn(['website', 'email', 'has_menu', 'website_checked_at', 'email_checked_at']);
        });
    }
};
