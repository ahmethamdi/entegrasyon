<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import BrandMark from '../Components/BrandMark.vue';
import { useI18n } from '../lib/i18n';

/*
 * YÖNETİM ÇERÇEVESİ — satıcı panelinden (PanelLayout) ayrı.
 *
 * Satıcı menüsü kiracıya bağlıdır; yönetim ekranlarında kiracı bağlamı
 * olmadığı için o menü boş kalıyordu. Burada yalnız yönetim bölümleri var.
 */
const { t } = useI18n();
const page = usePage();
const mobileOpen = ref(false);

const nav = [
    { href: '/yonetim', label: 'Özet', exact: true },
    { href: '/yonetim/sistem', label: 'Sistem sağlığı' },
    { href: '/yonetim/tenants', label: 'Müşteriler' },
    { href: '/yonetim/users', label: 'Kullanıcılar' },
    { href: '/yonetim/siparisler', label: 'Siparişler ve faturalar' },
    { href: '/yonetim/odemeler', label: 'Ödemeler' },
    { href: '/yonetim/kanallar', label: 'Kanal hataları' },
    { href: '/yonetim/plans', label: 'Planlar' },
    { href: '/yonetim/certification', label: 'Kanal sertifikasyonu' },
    { href: '/yonetim/contact-messages', label: 'İletişim mesajları' },
    { href: '/yonetim/denetim', label: 'Denetim kaydı' },
];

const path = computed(() => (page.url || '').split('?')[0]);
const isActive = (item) => (item.exact ? path.value === item.href : path.value.startsWith(item.href));
const email = computed(() => page.props.auth?.user?.email ?? '');

const logout = () => router.post('/yonetim/cikis');
</script>

<template>
    <div class="min-h-screen bg-stone-50">
        <a
            href="#main"
            class="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-60 focus:rounded focus:bg-stone-900 focus:px-3 focus:py-2 focus:text-sm focus:text-white"
        >
            {{ t('İçeriğe geç') }}
        </a>

        <div v-if="mobileOpen" class="fixed inset-0 z-40 bg-stone-900/40 lg:hidden" aria-hidden="true" @click="mobileOpen = false" />

        <aside
            id="yonetim-menu"
            class="fixed inset-y-0 left-0 z-50 flex w-60 flex-col border-r border-stone-200 bg-white transition-transform duration-200 ease-out lg:translate-x-0"
            :class="mobileOpen ? 'translate-x-0' : '-translate-x-full'"
        >
            <div class="border-b border-stone-200 px-5 py-4">
                <BrandMark size="md" />
                <p class="mt-1 text-xs font-semibold uppercase tracking-wide text-stone-500">{{ t('Yönetim') }}</p>
            </div>

            <nav class="flex-1 overflow-y-auto px-3 py-4" :aria-label="t('Yönetim menüsü')">
                <ul class="space-y-0.5">
                    <li v-for="item in nav" :key="item.href">
                        <Link
                            :href="item.href"
                            :aria-current="isActive(item) ? 'page' : undefined"
                            class="block rounded-[10px] px-3 py-2 text-sm transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                            :class="isActive(item) ? 'bg-stone-100 font-semibold text-stone-900' : 'text-stone-700 hover:bg-stone-100 hover:text-stone-900'"
                            @click="mobileOpen = false"
                        >
                            {{ t(item.label) }}
                        </Link>
                    </li>
                </ul>
            </nav>

            <div class="border-t border-stone-200 px-3 py-4 text-sm">
                <p class="truncate px-3 text-xs text-stone-500" :title="email">{{ email }}</p>
                <Link href="/panel" class="mt-2 block rounded-[10px] px-3 py-2 text-stone-700 transition hover:bg-stone-100 hover:text-stone-900">
                    {{ t('Satıcı paneline geç') }}
                </Link>
                <button
                    type="button"
                    class="block w-full rounded-[10px] px-3 py-2 text-left text-stone-700 transition hover:bg-stone-100 hover:text-stone-900"
                    @click="logout"
                >
                    {{ t('Çıkış') }}
                </button>
            </div>
        </aside>

        <header class="sticky top-0 z-30 flex items-center gap-3 border-b border-stone-200 bg-white px-4 py-3 lg:hidden">
            <button
                type="button"
                class="rounded-[10px] border border-stone-300 px-3 py-1.5 text-sm text-stone-700"
                aria-controls="yonetim-menu"
                :aria-expanded="mobileOpen"
                @click="mobileOpen = !mobileOpen"
            >
                {{ t('Menü') }}
            </button>
            <BrandMark size="sm" />
            <span class="text-xs font-semibold uppercase tracking-wide text-stone-500">{{ t('Yönetim') }}</span>
        </header>

        <div class="lg:pl-60">
            <main id="main" tabindex="-1" class="mx-auto max-w-6xl px-4 pb-16 pt-6 sm:px-6 lg:px-10 lg:pt-8">
                <slot />
            </main>
        </div>
    </div>
</template>
