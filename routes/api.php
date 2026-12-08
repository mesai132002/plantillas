<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\{AuthController,DepartmentController,EmployeeController,AttendanceController,PayrollController,FinancialController};
Route::post('/login',[AuthController::class,'login'])->middleware('throttle:5,1');
Route::middleware('auth:sanctum')->group(function(){
 Route::get('/me',[AuthController::class,'me']);Route::post('/logout',[AuthController::class,'logout']);
 Route::get('/departments',[DepartmentController::class,'index'])->middleware('permission:hr.read');
 Route::post('/departments',[DepartmentController::class,'store'])->middleware('permission:hr.write');
 Route::get('/employees',[EmployeeController::class,'index'])->middleware('permission:hr.read');
 Route::post('/employees',[EmployeeController::class,'store'])->middleware('permission:hr.write');
 Route::post('/employees/{employee}/relationships',[EmployeeController::class,'relationship'])->middleware('permission:hr.write');
 Route::get('/attendance',[AttendanceController::class,'index'])->middleware('permission:attendance.read');
 Route::post('/attendance/import',[AttendanceController::class,'import'])->middleware('permission:attendance.import');
 Route::post('/payroll/runs',[PayrollController::class,'create'])->middleware('permission:payroll.create');
 Route::post('/payroll/runs/{run}/calculate',[PayrollController::class,'calculate'])->middleware('permission:payroll.calculate');
 Route::post('/payroll/runs/{run}/submit',[PayrollController::class,'submit'])->middleware('permission:payroll.submit');
 Route::post('/payroll/runs/{run}/approve',[PayrollController::class,'approve'])->middleware('permission:payroll.approve');
 Route::post('/payroll/runs/{run}/lock',[PayrollController::class,'lock'])->middleware('permission:payroll.lock');
 Route::post('/treasury/runs/{run}/bank-file',[FinancialController::class,'bankFile'])->middleware('permission:treasury.dispersion');
 Route::post('/cfdi/runs/{run}/request',[FinancialController::class,'cfdiRequest'])->middleware('permission:cfdi.issue');
 Route::post('/accounting/runs/{run}/post',[FinancialController::class,'postAccounting'])->middleware('permission:accounting.post');
});
