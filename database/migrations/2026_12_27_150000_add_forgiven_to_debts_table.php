<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
  /**
  * Run the migrations.
  */
  public function up(): void
  {
    // What the user gave up collecting of what is owed to them, and since when. It moves no money.
    Schema::table('debts', function (Blueprint $table) {
      $table->float("forgiven")->nullable()->after("parts");
      $table->date("forgiven_on")->nullable()->after("forgiven");
    });

    DB::statement("alter table debts add constraint debts_forgiven check ((forgiven is null and forgiven_on is null) or (direction = 'lent' and forgiven > 0 and forgiven_on is not null))");
  }

  /**
  * Reverse the migrations.
  */
  public function down(): void
  {
    DB::statement("alter table debts drop constraint if exists debts_forgiven");

    Schema::table('debts', fn(Blueprint $table) => $table->dropColumn(["forgiven", "forgiven_on"]));
  }
};
