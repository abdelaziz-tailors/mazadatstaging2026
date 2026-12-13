<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPlaybackManifestToAuctionRecordings extends Migration
{
    public function up()
    {
        Schema::table('auction_recordings', function (Blueprint $table) {
            $table->text('playback_manifest')->nullable();
        });
    }

    public function down()
    {
        Schema::table('auction_recordings', function (Blueprint $table) {
            $table->dropColumn('playback_manifest');
        });
    }
}
