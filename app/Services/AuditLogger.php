<?php
namespace App\Services;
use App\Models\AuditEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
class AuditLogger {
 public function record(string $action, string $entityType, string|int|null $entityId, array $payload=[], ?string $reason=null): AuditEvent {
  return DB::transaction(function() use($action,$entityType,$entityId,$payload,$reason) {
   // Serializa escritores de la cadena dentro de la transacción PostgreSQL.
   DB::select("SELECT pg_advisory_xact_lock(hashtext('sing_audit_chain'))");
   $last=AuditEvent::query()->orderByDesc('id')->first();
   $previous=$last?->event_hash ?? str_repeat('0',64);
   $created=now()->utc()->format('Y-m-d\\TH:i:s.u\\Z');
   $canonical=json_encode(['action'=>$action,'entity_type'=>$entityType,'entity_id'=>(string)$entityId,
    'reason'=>$reason,'payload'=>$payload,'previous_hash'=>$previous,'created_at'=>$created],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
   $hash=hash_hmac('sha256',$canonical,(string)config('app.key'));
   return AuditEvent::create(['user_id'=>auth()->id(),'action'=>$action,'entity_type'=>$entityType,'entity_id'=>(string)$entityId,
    'reason'=>$reason,'payload'=>$payload,'previous_hash'=>$previous,'event_hash'=>$hash,'created_at'=>$created]);
  });
 }
}
