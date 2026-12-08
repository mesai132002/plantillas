<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class PayrollItemLine extends Model { protected $fillable=['payroll_item_id','payroll_concept_id','kind','amount','metadata']; protected function casts():array{return ['amount'=>'decimal:2','metadata'=>'array'];} }
