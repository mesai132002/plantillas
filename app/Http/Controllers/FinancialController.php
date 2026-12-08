<?php
namespace App\Http\Controllers;
use App\Models\PayrollRun;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
class FinancialController {
 public function bankFile(PayrollRun $run, Request $r, AuditLogger $audit){
  abort_unless($run->status==='locked',409,'La corrida debe estar bloqueada.');
  // Solo genera un lote interno sin datos bancarios: el layout productivo requiere contrato y pruebas con el banco.
  $batch=['run_id'=>$run->id,'employees'=>$run->items()->count(),'net_total'=>$run->totals['net']??'0.00','status'=>'prepared_not_sent'];
  $audit->record('treasury.bank_batch_prepared','payroll_run',$run->id,$batch);
  return response()->json($batch,202);
 }
 public function cfdiRequest(PayrollRun $run, Request $r, AuditLogger $audit){
  abort_unless(in_array($run->status,['locked','bank_generated','paid'],true),409);
  $payload=['run_id'=>$run->id,'status'=>'pending_pac','message'=>'Pendiente de integración con PAC autorizado; no es CFDI timbrado.'];
  $audit->record('cfdi.batch_requested','payroll_run',$run->id,$payload);return response()->json($payload,202);
 }
 public function postAccounting(PayrollRun $run, Request $r, AuditLogger $audit){
  abort_unless($run->status==='locked',409);
  $payload=['run_id'=>$run->id,'status'=>'pending_accounting_mapping','message'=>'Pendiente de mapeo de cuentas y validación CONAC institucional.'];
  $audit->record('accounting.post_requested','payroll_run',$run->id,$payload);return response()->json($payload,202);
 }
}
