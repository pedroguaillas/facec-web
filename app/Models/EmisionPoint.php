<?php

namespace App\Models;

use App\Models\Order\Order;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmisionPoint extends Model
{
    use HasFactory;

    protected $casts = [
        'lote' => 'integer',
    ];

    protected $fillable = [
        'branch_id', 'point', 'enabled',
        'invoice', 'creditnote', 'retention',
        'referralguide', 'settlementonpurchase',
        'lot', 'recognition',
    ];

    /**
     * El punto de emisión no se guarda como FK en `Order` — se deriva del
     * establecimiento/punto ya codificados en la serie del comprobante
     * (`serie` = "estab-ptoEmi-secuencial").
     */
    public static function forOrder(Order $order): self
    {
        $point = (int) explode('-', $order->serie)[1];

        return self::where('branch_id', $order->branch_id)
            ->where('point', $point)
            ->firstOrFail();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
