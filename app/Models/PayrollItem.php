<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
class PayrollItem extends Model {
 protected $fillable=['payroll_run_id','employee_id','relationship_id','gross_total','deduction_total','net_total','snapshot'];
 protected function casts():array{return ['gross_total'=>'decimal:2','deduction_total'=>'decimal:2','net_total'=>'decimal:2','snapshot'=>'array'];}
 public function lines():HasMany{return $this->hasMany(PayrollItemLine::class);}
}
