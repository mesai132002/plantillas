<?php
namespace App\Http\Controllers;
use App\Models\AttendanceRecord;
use App\Services\{AttendanceImportService,AuditLogger};
use Illuminate\Http\Request;
class AttendanceController {
 public function index(Request $r){$q=AttendanceRecord::with(['employee','attendanceCode'])->orderByDesc('attendance_date');if($r->filled('from'))$q->whereDate('attendance_date','>=',$r->date('from'));if($r->filled('to'))$q->whereDate('attendance_date','<=',$r->date('to'));return $q->paginate(100);}
 public function import(Request $r, AttendanceImportService $service, AuditLogger $audit){
  $d=$r->validate(['rows'=>'required|array|min:1|max:5000','rows.*.employee_no'=>'required|string',
   'rows.*.date'=>'required|date_format:Y-m-d','rows.*.code'=>'required|integer|between:1,11',
   'rows.*.source'=>'nullable|in:department,hr','rows.*.source_key'=>'nullable|string|max:128',
   'rows.*.department_id'=>'nullable|integer|exists:departments,id','rows.*.arrival_time'=>'nullable|date_format:H:i:s',
   'rows.*.notes'=>'nullable|string|max:500']);
  $result=$service->import($d['rows'],$r->user()->id);$audit->record('attendance.imported','attendance_batch',null,$result);
  return response()->json($result);
 }
}
