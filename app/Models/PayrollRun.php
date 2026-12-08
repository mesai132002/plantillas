<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
class PayrollRun extends Model {
 protected $fillable=['payroll_period_id','run_no','status','created_by','calculated_at','submitted_at','approved_at','locked_at','totals'];
 protected function casts():array{return ['calculated_at'=>'datetime','submitted_at'=>'datetime','approved_at'=>'datetime','locked_at'=>'datetime','totals'=>'array'];}
 public function payrollPeriod(){return $this->belongsTo(PayrollPeriod::class);}
 public function items():HasMany{return $this->hasMany(PayrollItem::class);}
}
