<?php

declare(strict_types=1);

namespace App\Domain\Orders\Models;

use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Invoicing\Models\Invoice;
use App\Domain\Orders\Enums\ExportType;
use App\Domain\Orders\Enums\OrderState;
use App\Support\Tenancy\BelongsToTenant;
use App\Support\Uuid\HasUuidV7;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Kanaldan alınan sipariş.
 *
 * Mimari Karar Dokümanı v2.2 · §4 · Orders, §5 · Sipariş alımı.
 *
 * (channel_connection_id, external_id) TEKİLDİR ve sipariş alımının
 * idempotency çıpasıdır: aynı sipariş ikinci kez geldiğinde
 * ON CONFLICT DO NOTHING dalına düşer ve stok ikinci kez düşmez.
 *
 * SİPARİŞ ASLA GERİ ALINMAZ: pazaryeri onu kabul etmiştir, bu otoriter
 * gerçektir. Stok yetmese bile sipariş kaydedilir ve bakiye negatife düşer.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $external_id
 * @property string $status ham kanal kelimesi — tanı için
 * @property string|null $export_type `ExportType`; null = yurt içi ya da bilinmiyor
 * @property string|null $destination_country ISO ülke kodu
 * @property string|null $state `OrderState` (ADR-001); null = henüz eşlenmedi
 */
class Order extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasUuidV7;

    protected $fillable = [
        'tenant_id',
        'channel_connection_id',
        'external_id',
        'external_number',
        'status',
        'financial_status',
        'state',
        'state_changed_at',
        'currency',
        'subtotal',
        'shipping_total',
        'tax_total',
        'grand_total',
        'placed_at',
        'customer_ref',
        'export_type',
        'destination_country',
    ];

    /** Tür; kolondaki değer tanınmıyorsa null — engel kararı `isExport()`'tadır. */
    public function exportType(): ?ExportType
    {
        return $this->export_type === null ? null : ExportType::tryFrom($this->export_type);
    }

    /** Yurt içi faturası kesilemeyecek sipariş. */
    public function isExport(): bool
    {
        return $this->export_type !== null;
    }

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'shipping_total' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'placed_at' => 'datetime',
            'state_changed_at' => 'datetime',
            'customer_ref' => 'encrypted:array',
        ];
    }

    /**
     * Kargolanmayı bekleyen sipariş — ödenmiş, iptal edilmemiş, kargo yok.
     *
     * Durum KANALIN kelimesidir ve her kanal farklı konuşur: Woo
     * `processing`, Shopify ödenmiş/kargolanmamış (`paid`, `partially_paid`,
     * `partial`), Trendyol `Created`/`Picking`/`Invoiced`.
     *
     * İZİN LİSTESİDİR, YASAK LİSTESİ DEĞİL: bilinmeyen bir durum "kargo
     * bekliyor" sayılsaydı ödenmemiş (`pending`, `on-hold`) siparişler de
     * satıcıya "hemen gönder" diye gösterilir ve parası alınmamış mal
     * yola çıkardı. Tanınmayan durum sayılmaz; eksik görünür, yanlış değil.
     *
     * 30 GÜN SINIRI: içe aktarılmış eski siparişlerin kanalda kapanmış ama
     * bize hiç güncellenmemiş olanları listeyi kalıcı olarak şişirirdi.
     *
     * @param  Builder<Order>  $query
     */
    public function scopeAwaitingShipment(Builder $query): void
    {
        // KANONİK DURUM (ADR-001). Eşlenmemiş (geri doldurma öncesi) satır
        // eski ham izin listesine düşer — geçiş döneminde görünmez olmasın.
        $query->where(static function (Builder $q): void {
            $q->where('orders.state', OrderState::AWAITING_SHIPMENT->value)
                ->orWhere(static function (Builder $legacy): void {
                    $legacy->whereNull('orders.state')->whereRaw('lower(orders.status) IN (?, ?, ?, ?, ?, ?, ?)', [
                        'processing', 'paid', 'partially_paid', 'partial', 'created', 'picking', 'invoiced',
                    ]);
                });
        })
            ->whereRaw('coalesce(orders.placed_at, orders.created_at) >= ?', [now()->subDays(30)])
            ->whereDoesntHave('fulfillments');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class, 'channel_connection_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class);
    }

    public function fulfillments(): HasMany
    {
        return $this->hasMany(Fulfillment::class);
    }

    /** Siparişin SATIŞ faturası — iade/iptal kayıtları `invoiceCorrections()`. */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class)->where('kind', Invoice::KIND_SALE);
    }

    /** Satış faturasının düzeltmeleri (iade, iptal) — ADR-007. */
    public function invoiceCorrections(): HasMany
    {
        return $this->hasMany(Invoice::class)->where('kind', '!=', Invoice::KIND_SALE);
    }
}
