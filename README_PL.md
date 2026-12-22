# Moduł Płatności Tpay dla Magento 2

### Podstawowe informacje

Oficjalny moduł szybkich płatności online za pośrednictwem Tpay na platformie Magento 2.

### Funkcje

- Wiele metod płatności: e-przelew, BLIK, płatności kartowe, ratalne i odroczone
- Najwyższe standardy bezpieczeństwa: PCI DSS Level 1, szyfrowanie TLS, status KIP
- Zwroty wykonywane z poziomu panelu sklepu
- Obsługa waluty innej niż PLN za pośrednictwem kart płatniczych
- Możliwość użycia konta Sandbox (od wersji modułu: 2.0.0)

### Wymagania

- Sklep z dostepna walutą Polski Złoty (PLN)
- Program composer na serwerze
- Aktywne konto w [Tpay.com](https://tpay.com)
- Uruchomiony dostęp na koncie do Open API

#### Wersja modułu od 2.0.0

- Wersja Magento od 2.3.0
- Wersja PHP zgodna z wymaganiami platformy sprzedażowej

#### Wersja modułu do 2.0.0

- Wersja Magento od 2.0.0
- Wersja PHP zgodna z wymaganiami platformy sprzedażowej

### Instalacja modułu przez Composer

1. Pobierz moduł Tpay. W głównym folderze Magento wpisz komendę:

   ```
   composer require tpaycom/magento2basic
   ```

2. Uruchom moduł Tpay. W głównym folderze Magento wpisz komendę:

   ```
   php bin/magento module:enable Tpay_Magento2
   php bin/magento setup:upgrade
   php bin/magento setup:di:compile
   php bin/magento setup:static-content:deploy
   ```

3. W panelu administacyjnym przejdź do konfiguracji modułu Tpay: Stores -> Configuration -> Payment Methods -> tpay.com.

### [Konfiguracja bramki płatniczej](https://support.tpay.com/pl/developer/addons/magento/instrukcja-konfiguracji-wtyczki-tpay-dla-magento-2)

### [Konfiguracja zwrotów z panelu administarcyjnego Magento2](https://support.tpay.com/pl/developer/addons/magento/instrukcja-realizacji-zwrotow-za-pomoca-wtyczki-tpay-dla-magento-2)

### [Konfiguracja osbługi waluty innej niż PLN](https://support.tpay.com/pl/developer/addons/magento/instrukcja-obslugi-wielu-walut-we-wtyczce-tpay-dla-magento-2)

### Obsługa GraphQL

Możliwa jest integracja tego rozwiązania z naszą wtyczką. Repozytorium znajdziesz
[tutaj](https://github.com/tpay-com/tpay-magento2-graphql).

### Obsługa Hyvä Checkout

Do poprawnego działania z Hyvä Checkout potrzebny jest dodatkowy moduł kompatybilności.
Repozytorium znajdziesz [tutaj](https://github.com/tpay-com/tpay-hyva-checkout)

### Powiadomienia Tpay: własny root CA (środowiska testowe i staging)

Powiadomienia Tpay są podpisane (JWS). Certyfikat podpisu jest weryfikowany względem CA Tpay, który biblioteka
Tpay OpenAPI pobiera ze stałego adresu Tpay (`/x509/tpay-jws-root.pem` na hoście środowiska) i trzyma w cache przez
2 godziny, więc w sklepie produkcyjnym i w trybie sandbox nie trzeba niczego konfigurować.

Własny root CA jest opcjonalny. Jest potrzebny tylko wtedy, gdy powiadomienia podpisuje inny urząd certyfikacji
(środowisko testowe z mockiem Tpay) albo gdy celowo przypinasz CA Tpay do lokalnego pliku. Ustaw bezwzględną ścieżkę
pliku PEM w `app/etc/env.php`:

```php
'tpay' => [
    'jws_root_ca_file' => '/var/www/certs/tpay-test-root-ca.pem',
],
```

- Plik zastępuje CA Tpay pobierany z Tpay dla wszystkich sklepów, w trybie produkcyjnym i sandbox (CA nie jest wtedy
  pobierany). Może zawierać więcej niż jeden certyfikat.
- To kotwica zaufania powiadomień o płatnościach: kto może ją zmienić, może potwierdzać płatności. Ustawia się ją
  wyłącznie w `app/etc/env.php` (albo, w wersjach Magento czytających zmienne `MAGENTO_DC_*`, zmienną środowiskową
  serwera `MAGENTO_DC_TPAY__JWS_ROOT_CA_FILE`), nigdy w panelu administracyjnym ani w bazie danych. Plik powinien być czytelny dla serwera WWW, a zapisywalny tylko dla
  użytkownika wdrożeniowego.
- Jeśli ustawienie wskazuje plik, który nie istnieje, nie daje się odczytać albo nie zawiera certyfikatu,
  powiadomienia są odrzucane (powód trafia do logu Magento). Moduł nigdy nie wraca wtedy do CA Tpay pobieranego z Tpay.
- Usuń ustawienie, aby wrócić do CA Tpay pobieranego z Tpay.

### Wsparcie techniczne

W przypadku dodatkowych pytań zapraszamy do kontaktu z Działem Obsługi Klienta Tpay pod tym
[linkiem](https://tpay.com/kontakt)

### [Changelog](https://github.com/tpay-com/tpay-magento2-basic/releases)
