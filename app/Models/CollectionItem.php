<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CollectionItem extends Model
{
  public $timestamps = false;

  protected $guarded = ["id"];

  protected $casts = [
    "amount" => "float",
  ];

  public function collection() {
    return $this->belongsTo(Collection::class);
  }

  public function debt() {
    return $this->belongsTo(Debt::class);
  }
}
