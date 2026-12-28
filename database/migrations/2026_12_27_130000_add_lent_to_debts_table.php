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
    // The same records hold both directions: `owe` is what the user owes, `lent` what is owed to them. The part of another person in an
    // expense is a `lent` record that points to it.
    Schema::table('debts', function (Blueprint $table) {
      $table->string("direction", 4)->default("owe")->after("user_id");
      $table->unsignedBigInteger("expense_id")->nullable()->after("person_id");
      $table->foreign("expense_id")->references("id")->on("expenses")->onUpdate("cascade")->onDelete("cascade");
      $table->index("expense_id");
    });

    DB::statement("alter table debts add constraint debts_direction check (direction in ('owe', 'lent'))");
    DB::statement("alter table debts add constraint debts_expense_lent check (expense_id is null or direction = 'lent')");
  }

  /**
  * Reverse the migrations.
  */
  public function down(): void
  {
    // Without the column, what is owed to the user would read as owed by them.
    DB::statement("delete from debts where direction = 'lent'");
    DB::statement("alter table debts drop constraint if exists debts_expense_lent");
    DB::statement("alter table debts drop constraint if exists debts_direction");

    Schema::table('debts', function (Blueprint $table) {
      $table->dropForeign(["expense_id"]);
      $table->dropIndex(["expense_id"]);
      $table->dropColumn(["direction", "expense_id"]);
    });
  }
};
