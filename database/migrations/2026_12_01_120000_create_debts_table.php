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
    // What the user owes to a person for something that person paid for them (phase 3.10b). The debt is not an expense and touches no
    // account: it is paid with ordinary expenses linked to it (`expenses.debt_id`), which are what count as spending, when they are paid.
    Schema::create('debts', function (Blueprint $table) {
      $table->id();
      $table->unsignedBigInteger("user_id");
      $table->foreign("user_id")->references("id")->on("users")->onUpdate("cascade")->onDelete("cascade");
      $table->string("person");
      $table->float("amount");
      $table->string("currency", 3)->default("MXN");
      $table->date("date");
      $table->text("description")->nullable();
      // The category of what was bought: its payments are expenses of this category.
      $table->unsignedBigInteger("category_id")->nullable();
      $table->foreign("category_id")->references("id")->on("categories")->onUpdate("cascade")->nullOnDelete();
      $table->timestampsTz(2);
      $table->index("user_id");
    });

    DB::statement("alter table debts add constraint debts_amount_positive check (amount > 0)");

    Schema::table('expenses', function (Blueprint $table) {
      // The debt this expense pays; deleting the debt leaves it as the ordinary expense it is.
      $table->unsignedBigInteger("debt_id")->nullable()->after("category_id");
      $table->foreign("debt_id")->references("id")->on("debts")->onUpdate("cascade")->nullOnDelete();
      $table->index("debt_id");
    });

    // Only a plain expense can pay a debt: an instalment or a recurring one bills over several periods.
    DB::statement("alter table expenses add constraint expenses_debt_plain check (debt_id is null or (instalments is null and recurs_every is null))");
  }

  /**
  * Reverse the migrations.
  */
  public function down(): void
  {
    DB::statement("alter table expenses drop constraint if exists expenses_debt_plain");

    Schema::table('expenses', function (Blueprint $table) {
      $table->dropForeign(["debt_id"]);
      $table->dropIndex(["debt_id"]);
      $table->dropColumn("debt_id");
    });

    Schema::dropIfExists('debts');
  }
};
