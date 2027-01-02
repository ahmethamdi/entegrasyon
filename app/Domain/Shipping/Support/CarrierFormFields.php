<?php

declare(strict_types=1);

namespace App\Domain\Shipping\Support;

use App\Domain\Shipping\Models\CarrierAccount;
use App\Domain\Shipping\Providers\Geliver\GeliverServices;
use Illuminate\Validation\Rule;

/**
 * Kargo ayarları formunun firma başına alanları — doğrulama kuralı ve
 * ekranda gösterilip gösterilmeyeceği TEK yerde.
 *
 * `password` her firmada vardır, `username` Geliver dışında hepsinde
 * (Geliver tek API anahtarıyla çalışır; etiketler farklı olabilir);
 * diğerleri `credentials` dizisine aynı adla yazılır (şifreli). `public`
 * alanlar bağlandıktan sonra ekranda okunur (firma kodu, gönderici ili);
 * şifre ve API anahtarı ASLA geri gönderilmez.
 */
final class CarrierFormFields
{
    /**
     * @return list<array{name: string, label: string, type: string, required: bool, public: bool, rules: list<mixed>, help?: string, options?: array<string, string>}>
     */
    public static function for(string $provider): array
    {
        $base = [
            ['name' => 'username', 'label' => __('Web servis kullanıcı adı'), 'type' => 'text', 'required' => true, 'public' => false, 'rules' => ['required', 'string', 'max:100']],
            ['name' => 'password', 'label' => __('Web servis şifresi'), 'type' => 'password', 'required' => true, 'public' => false, 'rules' => ['required', 'string', 'max:200']],
        ];

        return match ($provider) {
            CarrierAccount::PROVIDER_HEPSIJET => [
                ['name' => 'username', 'label' => __('Entegrasyon kullanıcı adı'), 'type' => 'text', 'required' => true, 'public' => false, 'rules' => ['required', 'string', 'max:100']],
                ['name' => 'password', 'label' => __('Entegrasyon şifresi'), 'type' => 'password', 'required' => true, 'public' => false, 'rules' => ['required', 'string', 'max:200']],
                ['name' => 'api_key', 'label' => __('API anahtarı (HepsiJet verdiyse)'), 'type' => 'password', 'required' => false, 'public' => false, 'rules' => ['nullable', 'string', 'max:200']],
                ['name' => 'company_code', 'label' => __('Firma kısaltma kodu (barkod öneki)'), 'type' => 'text', 'required' => true, 'public' => true, 'rules' => ['required', 'string', 'regex:/^[A-Za-z0-9]{1,6}$/'], 'help' => __('HepsiJet\'in size verdiği kısaltma; gönderi barkodu bununla başlar.')],
                ['name' => 'sender_city', 'label' => __('Gönderici ili'), 'type' => 'text', 'required' => true, 'public' => true, 'rules' => ['required', 'string', 'max:64']],
                ['name' => 'sender_district', 'label' => __('Gönderici ilçesi'), 'type' => 'text', 'required' => true, 'public' => true, 'rules' => ['required', 'string', 'max:64']],
                ['name' => 'sender_address', 'label' => __('Gönderici adresi'), 'type' => 'text', 'required' => true, 'public' => false, 'rules' => ['required', 'string', 'min:10', 'max:500']],
                ['name' => 'sender_address_id', 'label' => __('Gönderici adres kodu (varsa)'), 'type' => 'text', 'required' => false, 'public' => false, 'rules' => ['nullable', 'string', 'max:64']],
                ['name' => 'xdock_code', 'label' => __('Depo kodu (varsa)'), 'type' => 'text', 'required' => false, 'public' => true, 'rules' => ['nullable', 'string', 'max:64']],
            ],
            CarrierAccount::PROVIDER_MNG => [
                ['name' => 'username', 'label' => __('MNG müşteri numarası'), 'type' => 'text', 'required' => true, 'public' => false, 'rules' => ['required', 'string', 'max:32']],
                ['name' => 'password', 'label' => __('MNG şifresi (kalıcı)'), 'type' => 'password', 'required' => true, 'public' => false, 'rules' => ['required', 'string', 'max:200'], 'help' => __('Müşteri numaranızı ve şifrenizi MNG şubenizden ya da müşteri temsilcinizden alırsınız.')],
            ],
            CarrierAccount::PROVIDER_GELIVER => [
                ['name' => 'password', 'label' => __('Geliver API anahtarı'), 'type' => 'password', 'required' => true, 'public' => false, 'rules' => ['required', 'string', 'max:2000'], 'help' => __('Geliver panelinden oluşturursunuz.')],
                ['name' => 'service_code', 'label' => __('Kargo firması'), 'type' => 'select', 'required' => true, 'public' => true, 'rules' => ['required', 'string', Rule::in(array_keys(GeliverServices::ALL))], 'options' => GeliverServices::ALL],
                ['name' => 'package_length', 'label' => __('Koli uzunluğu (cm)'), 'type' => 'number', 'required' => true, 'public' => true, 'rules' => ['required', 'numeric', 'min:1', 'max:300']],
                ['name' => 'package_width', 'label' => __('Koli genişliği (cm)'), 'type' => 'number', 'required' => true, 'public' => true, 'rules' => ['required', 'numeric', 'min:1', 'max:300']],
                ['name' => 'package_height', 'label' => __('Koli yüksekliği (cm)'), 'type' => 'number', 'required' => true, 'public' => true, 'rules' => ['required', 'numeric', 'min:1', 'max:300']],
                ['name' => 'package_weight', 'label' => __('Koli ağırlığı (kg)'), 'type' => 'number', 'required' => true, 'public' => true, 'rules' => ['required', 'numeric', 'min:0.1', 'max:100'], 'help' => __('Bu ölçüler her gönderide kullanılır. Kargo firması farklı ölçerse fark Geliver bakiyenize yansıyabilir.')],
                ['name' => 'sender_address_id', 'label' => __('Gönderici adres kimliği (isteğe bağlı)'), 'type' => 'text', 'required' => false, 'public' => false, 'rules' => ['nullable', 'string', 'max:64'], 'help' => __('Boş bırakılırsa Geliver hesabınızdaki varsayılan gönderici adresi kullanılır.')],
            ],
            default => $base,
        };
    }

    /** Formun altındaki açıklama: bilgiler nereden alınır, ne olur. */
    public static function hint(string $provider): string
    {
        return $provider === CarrierAccount::PROVIDER_GELIVER
            ? __('Açtığınız her gönderinin etiketi Geliver bakiyenizden satın alınır. Kaydetmeden önce anahtar Geliver\'de denenir.')
            : __('Web servis bilgilerini kargo şubenizden ya da müşteri temsilcinizden alırsınız. Kaydetmeden önce firmada denenir.');
    }

    /** @return array<string, list<mixed>> */
    public static function rules(string $provider): array
    {
        $rules = [];

        foreach (self::for($provider) as $field) {
            $rules[$field['name']] = $field['rules'];
        }

        return $rules;
    }
}
