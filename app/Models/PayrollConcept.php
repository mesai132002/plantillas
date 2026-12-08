<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class PayrollConcept extends Model { protected $fillable=['code','name','kind','calculation_method','value','taxable','budget_item','effective_from','effective_to','active']; protected function casts():array{return ['value'=>'decimal:6','taxable'=>'boolean','active'=>'boolean','effective_from'=>'date','effective_to'=>'date'];} }
