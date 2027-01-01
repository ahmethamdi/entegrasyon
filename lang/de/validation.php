<?php

declare(strict_types=1);

/*
 * Almanca doğrulama mesajları — YALNIZ tanıtım sitesinin iletişim formu
 * (`ContactMessageController`). Panel Almanca değildir; burada olmayan
 * kural Türkçeye düşer, forma yeni kural eklenirse buraya da eklenir
 * (ThreeLanguageSiteTest boş ve hatalı gönderimi sınar).
 */

return [
    'required' => 'Bitte füllen Sie das Feld „:attribute“ aus.',
    'string' => 'Das Feld „:attribute“ muss aus Text bestehen.',
    'email' => 'Bitte geben Sie im Feld „:attribute“ eine gültige E-Mail-Adresse ein.',
    'regex' => 'Das Format im Feld „:attribute“ ist ungültig.',
    'in' => 'Bitte wählen Sie im Feld „:attribute“ einen gültigen Eintrag.',
    'max' => [
        'string' => 'Das Feld „:attribute“ darf höchstens :max Zeichen enthalten.',
    ],
    'min' => [
        'string' => 'Das Feld „:attribute“ muss mindestens :min Zeichen enthalten.',
    ],
];
