<?php
namespace App\Http\Controllers;
use App\Models\{PayrollRun,PayrollPeriod};
use App\Services\{PayrollEngine,AuditLogger};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class PayrollController {
 public function create(Request $r, AuditLogger $audit){
  $d=$r->validate(['payroll_period_id'=>'required|exists:payroll_periods,id','run_no'=>'required|string|max:30']);
  $run=PayrollRun::create($d+['status'=>'draft','created_by'=>$r->user()->id]);
  $audit->record('payroll_run.created','payroll_run',$run->id,$d);return response()->json($run,201);
 }
 public function calculate(PayrollRun $run, PayrollEngine $engine, AuditLogger $audit){$result=$engine->calculate($run);$audit->record('payroll_run.calculated','payroll_run',$run->id,$result->totals ?? []);return $result->load('items.lines');}
 public function submit(PayrollRun $run, AuditLogger $audit){abort_unless($run->status==='calculated',409);$run->update(['status'=>'submitted','submitted_at'=>now()]);$audit->record('payroll_run.submitted','payroll_run',$run->id);return $run;}
 public function approve(PayrollRun $run, Request $r, AuditLogger $audit){
  abort_unless($run->status==='submitted',409);abort_if($run->created_by===$r->user()->id,403,'Separación de funciones: quien crea no aprueba.');
  $run->update(['status'=>'approved','approved_at'=>now()]);$audit->record('payroll_run.approved','payroll_run',$run->id);return $run;
 }
 public function lock(PayrollRun $run, AuditLogger $audit){
  abort_unless($run->status==='approved',409);$run->update(['status'=>'locked','locked_at'=>now()]);$audit->record('payroll_run.locked','payroll_run',$run->id);return $run;
 }
}
