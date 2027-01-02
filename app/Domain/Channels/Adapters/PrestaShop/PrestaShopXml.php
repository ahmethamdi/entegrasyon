<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\PrestaShop;

use DOMDocument;
use DOMElement;
use DOMNode;
use RuntimeException;

/**
 * PrestaShop Webservice XML'i: gövde kurma, tam kaydı birleştirme, izinler.
 *
 * ⚠️ GELEN XML SATICININ GİRDİĞİ SUNUCUDAN GELİR, GÜVENİLMEZDİR. DOCTYPE
 * taşıyan belge ayrıştırılmadan reddedilir (XXE ve varlık şişirme yalnız
 * DOCTYPE ile mümkündür), ağ erişimi `LIBXML_NONET` ile kapalıdır ve varlık
 * açma bayrağı (`LIBXML_NOENT`) verilmez.
 *
 * ⚠️ GİDEN DEĞER METİN DÜĞÜMÜDÜR, dizgi birleştirme yok: ürün adındaki `&`
 * ya da `<` gövdeyi bozamaz, alan enjekte edemez.
 */
final class PrestaShopXml
{
    /**
     * Yeni gövde: yalnız verilen alanlar.
     *
     * @param  array<string, scalar|null>  $fields
     */
    public static function build(string $node, array $fields): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->appendChild($document->createElement('prestashop'));
        $record = $root->appendChild($document->createElement($node));

        foreach ($fields as $name => $value) {
            self::setText($document, $record, (string) $name, $value);
        }

        return (string) $document->saveXML();
    }

    /**
     * Kanaldan okunan TAM kaydı değiştirip yazma gövdesine çevirir.
     *
     * PUT tam değiştirmedir: gönderilmeyen zorunsuz alan `null` olur. Bu
     * yüzden kayıt olduğu gibi taşınır, yalnız `$changes` değişir ve
     * `$drop` (yazılamaz alanlar, dokunulmayacak ilişkiler) çıkarılır.
     *
     * @param  array<string, scalar|null>  $changes
     * @param  list<string>  $drop
     * @param  list<string>  $dropEmpty  boşsa çıkarılacaklar (`null` kalsın, 0 olmasın)
     */
    public static function merge(string $xml, string $node, array $changes, array $drop, array $dropEmpty = []): string
    {
        $document = self::parse($xml);
        $record = self::child($document->documentElement, $node);

        if ($record === null || self::child($record, 'id') === null) {
            throw new RuntimeException("PrestaShop yanıtında <{$node}> kaydı yok; yazma yapılmadı.");
        }

        foreach ($drop as $name) {
            if (($element = self::child($record, $name)) !== null) {
                $record->removeChild($element);
            }
        }

        foreach ($dropEmpty as $name) {
            if (($element = self::child($record, $name)) !== null && trim($element->textContent) === '') {
                $record->removeChild($element);
            }
        }

        foreach ($changes as $name => $value) {
            self::setText($document, $record, $name, $value);
        }

        return (string) $document->saveXML();
    }

    /**
     * Kök `/api/` yanıtı: anahtarın kaynak başına izinleri.
     *
     * @return array<string, list<string>> kaynak => ['get', 'put', …]
     */
    public static function permissions(string $xml): array
    {
        $api = self::child(self::parse($xml)->documentElement, 'api');

        if ($api === null) {
            throw new RuntimeException('Yanıt PrestaShop webservice kökü değil (<api> yok).');
        }

        $permissions = [];

        foreach ($api->childNodes as $resource) {
            if (! $resource instanceof DOMElement) {
                continue;
            }

            $permissions[$resource->localName] = array_values(array_filter(
                ['get', 'put', 'post', 'patch', 'delete', 'head'],
                static fn (string $method): bool => $resource->getAttribute($method) === 'true',
            ));
        }

        return $permissions;
    }

    private static function parse(string $xml): DOMDocument
    {
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new RuntimeException('PrestaShop yanıtı DOCTYPE taşıyor; güvenlik için okunmadı.');
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $document = new DOMDocument;
            $loaded = trim($xml) !== '' && $document->loadXML(trim($xml), LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        // İkinci kapı: kodlaması farklı bir belge metin aramasını atlatabilir.
        if (! $loaded || $document->doctype !== null || $document->documentElement?->nodeName !== 'prestashop') {
            throw new RuntimeException('PrestaShop yanıtı geçerli bir webservice XML\'i değil.');
        }

        return $document;
    }

    private static function child(?DOMNode $parent, string $name): ?DOMElement
    {
        foreach ($parent?->childNodes ?? [] as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                return $child;
            }
        }

        return null;
    }

    private static function setText(DOMDocument $document, DOMNode $record, string $name, string|int|float|bool|null $value): void
    {
        $element = self::child($record, $name) ?? $record->appendChild($document->createElement($name));

        while ($element->firstChild !== null) {
            $element->removeChild($element->firstChild);
        }

        $element->appendChild($document->createTextNode(is_bool($value) ? (string) (int) $value : (string) $value));
    }
}
