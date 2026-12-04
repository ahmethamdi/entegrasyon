// Yönetim · kanal ekranlarının ortak etiketleri. Metinler t() ile çevrilir.

const errorClasses = {
    RATE_LIMITED: 'Hız sınırı',
    SERVER_ERROR: 'Kanal sunucu hatası',
    TIMEOUT: 'Zaman aşımı',
    NETWORK: 'Ağ hatası',
    CONFLICT: 'Çakışma',
    VALIDATION: 'Ürün verisi reddedildi',
    AUTHENTICATION: 'Anahtar geçersiz',
    NOT_FOUND: 'Kanalda bulunamadı',
};

const health = {
    healthy: 'Sağlıklı',
    degraded: 'Aksıyor',
    unhealthy: 'Sağlıksız',
    unknown: 'Henüz ölçülmedi',
};

export const errorClassLabel = (code) => errorClasses[code] ?? (code === '?' ? 'Sınıfsız' : code);
export const healthLabel = (code) => health[code] ?? code;
