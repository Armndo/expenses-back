<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A deposit of someone who owes the user. What it paid of each record is in `items`. */
class Collection extends Model
{
  protected $dateFormat = "Y-m-d H:i:sO";

  protected $guarded = ["id"];

  protected $hidden = ["user_id", "created_at", "updated_at"];

  protected $casts = [
    "amount" => "float",
  ];

  public function contact() {
    return $this->belongsTo(Person::class, "person_id");
  }

  public function source() {
    return $this->belongsTo(Source::class);
  }

  public function income() {
    return $this->belongsTo(Income::class);
  }

  public function items() {
    return $this->hasMany(CollectionItem::class)->orderBy("id");
  }
}
