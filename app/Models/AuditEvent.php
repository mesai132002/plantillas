<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class AuditEvent extends Model { public $timestamps=false; protected $fillable=['user_id','action','entity_type','entity_id','reason','payload','previous_hash','event_hash','created_at']; protected function casts():array{return ['payload'=>'array','created_at'=>'datetime'];} }
