<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Payment extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'patient_request_id',
        'cost_assistance_id',
        'travel_id',
        'payment_professional_id',
        'is_payment_bookmark',
        'is_payment_archived',
        'sigadoc',
        'creditor',
        'document_number',
    ];

    protected $casts = [
        'is_payment_bookmark' => 'boolean',
        'is_payment_archived' => 'boolean',
    ];

    protected $appends = [
        'status',
        'payment',
    ];

    /*
    |--------------------------------------------------------------------------
    | Relacionamentos
    |--------------------------------------------------------------------------
    */

    public function patientRequest(): BelongsTo
    {
        return $this->belongsTo(PatientRequest::class);
    }

    public function costAssistance(): BelongsTo
    {
        return $this->belongsTo(CostAssistance::class);
    }

    public function travel(): BelongsTo
    {
        return $this->belongsTo(Travel::class);
    }

    public function paymentProfessional(): BelongsTo
    {
        return $this->belongsTo(Professional::class, 'payment_professional_id');
    }

    public function paymentAttachments(): HasMany
    {
        return $this->hasMany(PaymentAttachment::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Accessors
    |--------------------------------------------------------------------------
    */

    /**
     * Indica se os dados obrigatórios do pagamento (SIGADOC, credor e
     * número do documento) estão preenchidos.
     */
    protected function status(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => filled($this->sigadoc)
                && filled($this->creditor)
                && filled($this->document_number),
        );
    }

    /**
     * Indica se o pagamento está com o profissional do usuário autenticado.
     */
    protected function payment(): Attribute
    {
        return Attribute::make(
            get: function (): bool {
                $professionalId = self::currentProfessionalId();

                return $professionalId !== null
                    && (int) $this->payment_professional_id === $professionalId;
            },
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Auxiliares
    |--------------------------------------------------------------------------
    */

    /**
     * ID do profissional do usuário autenticado, consultado uma única vez
     * por requisição (evita uma query por linha ao serializar listas).
     */
    private static function currentProfessionalId(): ?int
    {
        return once(function (): ?int {
            $userId = auth()->id();

            if (! $userId) {
                return null;
            }

            $id = Professional::where('user_id', $userId)->value('id');

            return $id !== null ? (int) $id : null;
        });
    }
}