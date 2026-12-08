<?php
namespace App\Services;
use App\Models\{PayrollRun,PayrollConcept,PayrollItem,PayrollItemLine,EmploymentRelationship,Employee};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class PayrollEngine {
 // 2026-12-07 (L6): decía «: array», pero devuelve la corrida recalculada y PayrollController usa ->totals y ->load(); PHP lo
 // rechazaba con TypeError (500). Solo cambió el tipo de retorno; el cálculo es el mismo.
 public function calculate(PayrollRun $run): PayrollRun {
  if(!in_array($run->status,['draft','calculated'],true)) throw ValidationException::withMessages(['status'=>'La corrida no admite recálculo.']);
  return DB::transaction(function() use($run) {
   $run->items()->delete();
   $period=$run->payrollPeriod;
   $concepts=PayrollConcept::where('active',true)->whereDate('effective_from','<=',$period->ends_on)
    ->where(fn($q)=>$q->whereNull('effective_to')->orWhereDate('effective_to','>=',$period->starts_on))->get();
   $grossAll='0.00'; $dedAll='0.00'; $netAll='0.00'; $count=0;
   $relationships=EmploymentRelationship::with('employee')->where('status','active')
    ->whereDate('start_date','<=',$period->ends_on)->where(fn($q)=>$q->whereNull('end_date')->orWhereDate('end_date','>=',$period->starts_on))->get();
   foreach($relationships as $rel) {
    $gross='0.00'; $deductions='0.00'; $lines=[];
    foreach($concepts as $concept) {
     $base=bcadd((string)$rel->monthly_base_salary,(string)$rel->monthly_compensation,2);
     $amount=match($concept->calculation_method) {
      'fixed'=>bcadd((string)$concept->value,'0',2),
      'percent_base'=>bcdiv(bcmul($base,(string)$concept->value,6),'100',2),
      'monthly_base_prorata'=>bcdiv(bcmul($base,(string)$concept->value,6),'100',2),
      default=>throw ValidationException::withMessages(['concept'=>"Método no soportado: {$concept->calculation_method}"])
     };
     if($concept->kind==='perception') $gross=bcadd($gross,$amount,2);
     else $deductions=bcadd($deductions,$amount,2);
     $lines[]=['concept'=>$concept,'amount'=>$amount];
    }
    $net=bcsub($gross,$deductions,2);
    if(bccomp($net,'0.00',2)<0) throw ValidationException::withMessages(['net'=>"Neto negativo para empleado interno {$rel->employee_id}."]);
    $item=PayrollItem::create(['payroll_run_id'=>$run->id,'employee_id'=>$rel->employee_id,'relationship_id'=>$rel->id,
     'gross_total'=>$gross,'deduction_total'=>$deductions,'net_total'=>$net,
     'snapshot'=>['labor_regime'=>$rel->labor_regime,'base_salary'=>$rel->monthly_base_salary,'compensation'=>$rel->monthly_compensation]]);
    foreach($lines as $line) PayrollItemLine::create(['payroll_item_id'=>$item->id,'payroll_concept_id'=>$line['concept']->id,
     'kind'=>$line['concept']->kind,'amount'=>$line['amount'],'metadata'=>['concept_code'=>$line['concept']->code]]);
    $grossAll=bcadd($grossAll,$gross,2);$dedAll=bcadd($dedAll,$deductions,2);$netAll=bcadd($netAll,$net,2);$count++;
   }
   $run->update(['status'=>'calculated','calculated_at'=>now(),'totals'=>['employees'=>$count,'gross'=>$grossAll,'deductions'=>$dedAll,'net'=>$netAll]]);
   return $run->fresh(['items']);
  });
 }
}
