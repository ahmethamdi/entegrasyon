<?php

declare(strict_types=1);

namespace Tests\Support\Channels;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;

/**
 * Durumlu sahte PrestaShop — davranış yayınlanmış kaynak koddan
 * (`docs/PRESTASHOP-API-NOTLARI.md`), bizim varsayımımızdan değil:
 *
 * - PUT TAM DEĞİŞTİRMEDİR: gönderilmeyen alan `null` olur; yazılamaz alan
 *   400 + kod 93.
 * - PATCH yalnız 8+; izinsizse 405.
 * - Boş liste `[]`; süzgeç `[a|b]`, tarih aralığı `[a,b]`.
 * - Hesaplanmış fiyat `price[ad][use_tax|use_ecotax]`.
 */
final class FakePrestaShop
{
    public const KEY = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ123456';

    public string $version = '8.2.0';

    public float $ratePercent = 20.0;

    /** Vergi kuralı hesaplanamıyor: sanal alanlar boş döner. */
    public bool $pricesUnavailable = false;

    public bool $patchAllowed = true;

    /** @var array<string, string> kaynak => izin öznitelikleri (varsayılanı ezer) */
    public array $permissions = [];

    /** @var array<string, list<array{0: int, 1: array<string, mixed>}>> "PUT stock_availables/5" => yanıt */
    public array $failures = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    public array $tables = [
        'products' => [], 'combinations' => [], 'stock_availables' => [], 'orders' => [], 'order_carriers' => [],
        'order_histories' => [], 'product_options' => [], 'product_option_values' => [], 'carriers' => [],
        'currencies' => [1 => ['id' => 1, 'iso_code' => 'TRY'], 2 => ['id' => 2, 'iso_code' => 'EUR']],
        'order_states' => [],
        'configurations' => [],
    ];

    /** @var list<string> "GET products" biçiminde, sırayla */
    public array $calls = [];

    /** @var list<array{0: string, 1: string}> yazma gövdeleri */
    public array $writes = [];

    private const READ_ONLY = ['manufacturer_name', 'quantity', 'new', 'position_in_category', 'type', 'id_default_image', 'id_default_combination'];

    public function __construct()
    {
        // ⚠️ Kimlikler bilinçli olarak kurulum varsayılanı DEĞİL (6 = iptal
        // değil): kimliği sabit yazan kod burada düşer.
        foreach (['PS_OS_CANCELED' => 31, 'PS_OS_ERROR' => 32, 'PS_OS_REFUND' => 33, 'PS_OS_SHIPPING' => 34, 'PS_OS_DELIVERED' => 35,
            'PS_OS_PREPARATION' => 36, 'PS_OS_PAYMENT' => 37, 'PS_OS_BANKWIRE' => 38, 'PS_OS_CHEQUE' => 39, 'PS_OS_COD_VALIDATION' => 40,
            'PS_TIMEZONE' => 'Europe/Istanbul', 'PS_CURRENCY_DEFAULT' => 1, 'PS_LANG_DEFAULT' => 2, 'PS_SHOP_DEFAULT' => 1] as $name => $value) {
            $this->config($name, $value);
        }

        foreach ([6 => 'Bilinmeyen özel', 31 => 'İptal edildi', 32 => 'Ödeme hatası', 33 => 'İade edildi', 34 => 'Kargoda', 35 => 'Teslim edildi',
            36 => 'Hazırlanıyor', 37 => 'Ödeme alındı', 38 => 'Havale bekleniyor', 40 => 'Kapıda ödeme', 41 => 'Müşteri vazgeçti', 42 => 'Depoda ödendi'] as $id => $name) {
            $this->tables['order_states'][$id] = [
                'id' => $id, 'name' => $name,
                'paid' => in_array($id, [34, 35, 36, 37, 42], true) ? '1' : '0',
                'shipped' => in_array($id, [34, 35], true) ? '1' : '0',
            ];
        }
    }

    public function config(string $name, string|int $value, ?int $shop = null): void
    {
        $id = count($this->tables['configurations']) + 1;
        $this->tables['configurations'][$id] = ['id' => $id, 'name' => $name, 'value' => (string) $value, 'id_shop' => $shop ?? '', 'id_shop_group' => ''];
    }

    /** @param array<string, mixed> $extra */
    public function product(int $id, string $reference, float $price, int $quantity = 0, array $extra = []): void
    {
        $this->tables['products'][$id] = [
            'id' => $id, 'reference' => $reference, 'price' => number_format($price, 6, '.', ''), 'active' => '1', 'state' => '1',
            'name' => 'Ürün '.$id, 'description' => '<p>A & B</p>', 'ecotax' => '0.000000', 'ean13' => '', 'low_stock_threshold' => '',
            'id_category_default' => '2', 'manufacturer_name' => 'Marka', 'quantity' => '0', 'type' => 'simple', 'cache_default_attribute' => '0',
            'id_default_image' => '', 'associations' => ['categories' => [['id' => '2']]], ...$extra,
        ];
        $this->stock(1000 + $id, $id, 0, $quantity);
    }

    /** @param array<string, mixed> $extra */
    public function combination(int $id, int $productId, string $reference, float $impact, int $quantity = 0, array $extra = []): void
    {
        $this->tables['combinations'][$id] = [
            'id' => $id, 'id_product' => (string) $productId, 'reference' => $reference, 'price' => number_format($impact, 6, '.', ''),
            'ean13' => '', 'minimal_quantity' => '1', 'associations' => [], ...$extra,
        ];
        $this->tables['products'][$productId]['cache_default_attribute'] = (string) $id;
        $this->stock(2000 + $id, $productId, $id, $quantity);
    }

    public function stock(int $id, int $productId, int $attributeId, int $quantity, int $shop = 1): void
    {
        $this->tables['stock_availables'][$id] = [
            'id' => $id, 'id_product' => (string) $productId, 'id_product_attribute' => (string) $attributeId, 'id_shop' => (string) $shop,
            'id_shop_group' => '0', 'quantity' => (string) $quantity, 'depends_on_stock' => '0', 'out_of_stock' => '2', 'location' => 'Raf A & B',
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    public function order(int $id, int $state, array $rows, string $updated = '2027-01-02 12:00:00', array $extra = []): void
    {
        $this->tables['orders'][$id] = [
            'id' => $id, 'reference' => 'XKBKNABJK', 'current_state' => (string) $state, 'id_currency' => '1', 'id_customer' => '77', 'id_shop' => '1',
            'id_address_delivery' => '5', 'note' => 'Ali Veli 0555', 'date_add' => '2027-01-02 11:30:00', 'date_upd' => $updated,
            'total_paid_tax_incl' => '250.000000', 'total_paid_tax_excl' => '208.333333', 'total_products_wt' => '230.000000',
            'total_shipping_tax_incl' => '20.000000', 'total_discounts_tax_incl' => '0.000000',
            'associations' => ['order_rows' => $rows], ...$extra,
        ];
    }

    /** @return array<string, mixed> */
    public static function row(int $id, int $productId, int $attributeId, string $reference, int $quantity, string $incl = '60.000000', string $excl = '50.000000'): array
    {
        return ['id' => (string) $id, 'product_id' => (string) $productId, 'product_attribute_id' => (string) $attributeId, 'product_quantity' => (string) $quantity,
            'product_name' => 'Kalem '.$id, 'product_reference' => $reference, 'product_price' => $excl, 'unit_price_tax_incl' => $incl, 'unit_price_tax_excl' => $excl];
    }

    public function install(): void
    {
        Http::fake(fn (Request $request) => $this->handle($request));
    }

    public function called(string $prefix): int
    {
        return count(array_filter($this->calls, static fn (string $c): bool => str_starts_with($c, $prefix)));
    }

    private function handle(Request $request): mixed
    {
        $parts = parse_url($request->url());
        parse_str($parts['query'] ?? '', $query);
        $path = trim(substr((string) $parts['path'], strpos((string) $parts['path'], '/api') + 4), '/');
        [$resource, $id] = [...explode('/', $path), null];
        $id = $id === null ? null : (int) $id;
        $method = $request->method();
        $this->calls[] = trim($method.' '.$path);

        if (($request->header('Authorization')[0] ?? '') !== 'Basic '.base64_encode(self::KEY.':')) {
            return $this->json(['errors' => [['code' => 18, 'message' => 'Invalid authentication key format']]], 401);
        }

        foreach ($this->failures as $prefix => [$status, $body]) {
            if (str_starts_with($method.' '.$path, $prefix)) {
                return $this->json($body, $status);
            }
        }

        if ($path === '') {
            return Http::response($this->root(), 200, ['PSWS-Version' => $this->version]);
        }

        return match ($method) {
            'GET' => $id === null ? $this->list($resource, $query) : $this->show($resource, $id, $query),
            'PUT', 'PATCH' => $this->write($method, $resource, (int) $id, $request->body()),
            'POST' => $this->create($resource, $request->body()),
            default => $this->json(['errors' => [['code' => 23, 'message' => 'Method']]], 405),
        };
    }

    /** @param array<string, mixed> $query */
    private function list(string $resource, array $query): mixed
    {
        $rows = array_values($this->tables[$resource]);

        foreach ($query['filter'] ?? [] as $field => $expression) {
            $inner = trim((string) $expression, '[]');

            $rows = array_values(array_filter($rows, static function (array $row) use ($field, $inner): bool {
                $value = (string) ($row[$field] ?? '');

                if (str_contains($inner, ',')) {
                    [$from, $to] = explode(',', $inner);

                    return $value >= $from && $value <= $to;
                }

                return in_array(mb_strtolower($value), array_map('mb_strtolower', explode('|', $inner)), true);
            }));
        }

        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        if (isset($query['limit'])) {
            [$offset, $count] = array_map('intval', explode(',', $query['limit']));
            $rows = array_slice($rows, $offset, $count);
        }

        $rows = array_map(fn (array $row): array => [...$row, ...$this->virtualPrices($resource, $row, $query['price'] ?? [])], $rows);

        if (($query['display'] ?? '') !== 'full') {
            $fields = explode(',', trim((string) ($query['display'] ?? 'id'), '[]'));
            $rows = array_map(static fn (array $row): array => array_intersect_key($row, array_flip($fields)), $rows);
        }

        return $this->json($rows === [] ? [] : [$resource => $rows]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, string>
     */
    private function virtualPrices(string $resource, array $row, array $fields): array
    {
        $product = $resource === 'combinations' ? $this->tables['products'][(int) $row['id_product']] : $row;
        $out = [];

        foreach ($fields as $name => $options) {
            $net = (float) $product['price'] + ($resource === 'combinations' ? (float) $row['price'] : 0);
            $taxed = ($options['use_tax'] ?? '1') === '1' ? $net * (1 + $this->ratePercent / 100) : $net;
            $ecotax = ($options['use_ecotax'] ?? '1') === '1' ? (float) ($product['ecotax'] ?? 0) : 0;
            $out[$name] = $this->pricesUnavailable ? '' : number_format($taxed + $ecotax, (int) ($options['decimals'] ?? 2), '.', '');
        }

        return $out;
    }

    /** @param array<string, mixed> $query */
    private function show(string $resource, int $id, array $query): mixed
    {
        $row = $this->tables[$resource][$id] ?? null;

        if ($row === null) {
            return $this->json(['errors' => [['code' => 36, 'message' => 'Not found']]], 404);
        }

        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><prestashop xmlns:xlink="http://www.w3.org/1999/xlink"/>');
        $node = $xml->addChild(self::singular($resource));

        foreach ($row as $name => $value) {
            if ($name === 'associations') {
                $node->addChild('associations')->addChild('categories')->addChild('category')->addChild('id', '2');
            } elseif (is_array($value)) {
                $field = $node->addChild($name);
                foreach ($value as $entry) {
                    $language = $field->addChild('language', htmlspecialchars((string) $entry['value'], ENT_XML1));
                    $language->addAttribute('id', (string) $entry['id']);
                }
            } else {
                $node->addChild($name, htmlspecialchars((string) $value, ENT_XML1));
            }
        }

        return Http::response($xml->asXML(), 200, ['PSWS-Version' => $this->version]);
    }

    private function write(string $method, string $resource, int $id, string $body): mixed
    {
        $this->writes[] = [$method.' '.$resource.'/'.$id, $body];

        if ($method === 'PATCH' && (! $this->patchAllowed || version_compare($this->version, '8.0.0', '<'))) {
            return $this->json(['errors' => [['code' => 25, 'message' => 'Method PATCH is not allowed for the resource']]], 405);
        }

        $record = simplexml_load_string($body)->{self::singular($resource)};

        if (! isset($this->tables[$resource][$id])) {
            return $this->json(['errors' => [['code' => 36, 'message' => 'Not found']]], 404);
        }

        $old = $this->tables[$resource][$id];
        $new = $method === 'PUT' ? array_map(static fn (): mixed => null, $old) : $old;
        $new['associations'] = $old['associations'] ?? [];

        foreach ($record->children() as $name => $value) {
            if ($resource === 'products' && in_array($name, self::READ_ONLY, true)) {
                return $this->json(['errors' => [['code' => 93, 'message' => 'parameter "'.$name.'" not writable']]], 400);
            }

            if ($name === 'associations') {
                $new['associations'] = [];
            } elseif (isset($value->language)) {
                $new[$name] = [];
                foreach ($value->language as $language) {
                    $new[$name][] = ['id' => (string) $language['id'], 'value' => (string) $language];
                }
            } else {
                $new[$name] = (string) $value;
            }
        }

        $new['id'] = $id;
        $this->tables[$resource][$id] = $new;

        return $this->json([self::singular($resource) => $new]);
    }

    private function create(string $resource, string $body): mixed
    {
        $this->writes[] = ['POST '.$resource, $body];
        $record = simplexml_load_string($body)->{self::singular($resource)};

        if ($resource === 'order_histories') {
            $this->tables['orders'][(int) $record->id_order]['current_state'] = (string) $record->id_order_state;
        }

        return $this->json([self::singular($resource) => ['id' => 1]], 201);
    }

    private function root(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><prestashop xmlns:xlink="http://www.w3.org/1999/xlink"><api shopName="Mağaza">';

        foreach (array_keys($this->tables) as $resource) {
            $attributes = $this->permissions[$resource] ?? 'get="true" put="true" post="true" patch="true" delete="false" head="true"';
            $xml .= '<'.$resource.' xlink:href="https://magaza.ornek.com/api/'.$resource.'" '.$attributes.'><description xlink:href="x" get="true">d</description></'.$resource.'>';
        }

        return $xml.'</api></prestashop>';
    }

    private static function singular(string $resource): string
    {
        return ['stock_availables' => 'stock_available', 'order_histories' => 'order_history'][$resource] ?? rtrim($resource, 's');
    }

    /** @param array<mixed> $body */
    private function json(array $body, int $status = 200): mixed
    {
        return Http::response($body, $status, ['PSWS-Version' => $this->version]);
    }
}
