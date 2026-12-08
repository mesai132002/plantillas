<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class PayrollPeriod extends Model { protected $fillable=['code','starts_on','ends_on','frequency','status']; protected function casts():array{return ['starts_on'=>'date','ends_on'=>'date'];} }
