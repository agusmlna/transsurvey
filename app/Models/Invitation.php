<?php
namespace App\Models;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
class Invitation extends Model {
  use BelongsToWorkspace;
  protected $fillable=['survey_id','client_id','ticket_id','ticket_status','channel','agent_id','agent_name','agent_email','expires_at','token_hash','token','recipient_email','recipient_name','draft_answers','started_at','completed_at','sent_at','reminder_at','reminder_count','is_demo'];
  protected function casts(): array {return ['token'=>'encrypted','access_code'=>'encrypted','draft_answers'=>'array','started_at'=>'datetime','completed_at'=>'datetime','sent_at'=>'datetime','expires_at'=>'datetime','reminder_at'=>'datetime','is_demo'=>'boolean'];}
  protected $hidden=['token','token_hash','draft_answers','access_code','access_code_hash','access_code_fingerprint'];
  public function survey(){return $this->belongsTo(Survey::class);}
  public function client(){return $this->belongsTo(Client::class);}
  public function response(){return $this->hasOne(SurveyResponse::class);}
  public function deliveries(){return $this->hasMany(EmailDelivery::class);}
  public function whatsapp(){return $this->hasMany(WhatsAppDelivery::class);}
  // An invitation always lives in its survey's workspace.
  protected function inheritedWorkspaceId(): ?int {return Survey::withoutGlobalScopes()->whereKey($this->survey_id)->value('workspace_id');}
  public function surveyUrl(): string {return route('survey.public',$this->token);}
  /** completed | pending (sudah dikirim, belum diisi) | draft (belum dikirim). */
  public function csatStatus(): string {
    if ($this->completed_at !== null) return 'completed';
    if ($this->sent_at !== null || $this->response !== null) return 'pending';
    if ($this->whatsapp->contains(fn ($delivery) => $delivery->isSettled())) return 'pending';
    if ($this->deliveries->contains(fn ($delivery) => in_array($delivery->status, ['sent','delivered','read'], true))) return 'pending';
    return 'draft';
  }
  public function csatChannel(): string {
    if ($this->whatsapp->isNotEmpty()) return 'whatsapp';
    // EasyChat (livechat) dikenali dari source tiket, apa pun cara tautannya sampai ke customer.
    if (\App\Services\Csat\CsatChannelRouter::isEasyChatSource($this->channel)) return 'easychat';
    if ($this->deliveries->isNotEmpty()) return 'email';
    // Tautan dari tombol TransCXP: TransSurvey tidak mengirim apa pun, jadi
    // kanalnya mengikuti sumber tiket ("WhatsApp", "whatsapp", dst.).
    $source = preg_replace('/[\s_\-]+/', '', strtolower(trim((string) $this->channel)));
    return $source === 'whatsapp' ? 'whatsapp' : 'email';
  }
  public function csatChannelLabel(): string {
    return match ($this->csatChannel()) {
      'whatsapp' => __('WhatsApp'),
      'easychat' => 'EasyChat',
      default => __('Email'),
    };
  }
}
