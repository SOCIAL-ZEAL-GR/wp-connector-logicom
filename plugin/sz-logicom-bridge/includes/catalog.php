<?php
defined('ABSPATH') || exit;

final class SZ_Logicom_Catalog {
    public static function number($value, $integer = false) {
        $v = trim((string) $value);
        if (preg_match('/^\d{1,3}(,\d{3})+\.\d+$/D', $v)) $v = str_replace(',', '', $v);
        if (!preg_match('/^\d+(?:\.\d+)?$/D', $v) || !is_finite((float) $v)) throw new RuntimeException('Μη έγκυρη τιμή ή ποσότητα στον κατάλογο.');
        if ($integer && floor((float) $v) != (float) $v) throw new RuntimeException('Μη ακέραιη ποσότητα αποθέματος.');
        return $integer ? (string) (int) $v : number_format((float) $v, 2, '.', '');
    }
    private static function text($value) {
        if (!is_scalar($value) && $value !== null) throw new RuntimeException('Μη έγκυρο πεδίο κειμένου.');
        $s = (string) $value;
        if (strlen($s) > 200000 || !preg_match('//u', $s) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $s)) throw new RuntimeException('Μη έγκυρο κείμενο XML.');
        return trim($s);
    }
    private static function list_of($value) {
        if (!is_array($value)) return array();
        return array_is_list($value) ? $value : array($value);
    }
    public static function normalize($r) {
        if (!is_array($r)) throw new RuntimeException('Μη έγκυρη εγγραφή προϊόντος.');
        $r = array_combine(array_map('trim', array_keys($r)), array_values($r));
        $sku = self::text($r['SKU'] ?? '');
        if ($sku === '' || strlen($sku) > 200) throw new RuntimeException('Προϊόν χωρίς έγκυρο SKU.');
        $p = $r['Price'] ?? null;
        $stock = $r['Inventory'] ?? null;
        if (!is_array($p) || !is_array($stock) || !isset($p['PriceExclVAT'], $stock['Quantity'])) throw new RuntimeException('Λείπει τιμή ή απόθεμα από προϊόν.');
        $currency = strtoupper(self::text($p['Currency'] ?? ''));
        if ($currency !== 'EUR') throw new RuntimeException('Η δοκιμαστική γέφυρα δέχεται μόνο κατάλογο EUR.');
        $out = array('product_code' => $sku, 'sku' => $sku, 'name' => self::text($r['Name'] ?? ''),
            'description' => self::text($r['Description'] ?? ''), 'manufacturer' => self::text($r['Manufacturer'] ?? ''),
            'category' => self::text($r['Category'] ?? ''), 'barcode' => self::text($r['Barcode'] ?? ''),
            'warranty' => self::text($r['Warranty'] ?? ''), 'is_esd' => self::text($r['IsESD'] ?? '0'),
            'is_eu_item' => self::text($r['IsEUItem'] ?? $r['Is EUItem'] ?? '0'),
            'price_excl_vat' => self::number($p['PriceExclVAT']), 'vat' => self::number($p['VAT'] ?? '0'),
            'recycle_tax' => self::number($p['RecycleTax'] ?? $p['Recycle Tax'] ?? $p['GreenTax'] ?? '0'),
            'currency' => $currency, 'quantity' => self::number($stock['Quantity'], true),
            'special_price' => isset($p['SpecialPrice']) && $p['SpecialPrice'] !== '' ? self::number($p['SpecialPrice']) : '',
            'special_start' => self::text($p['StartDate'] ?? ''), 'special_end' => self::text($p['EndDate'] ?? ''),
            'images' => array(), 'specifications' => array(), 'variants' => array(), 'incoming' => array(), 'volume_prices' => array());
        if ($out['name'] === '') throw new RuntimeException('Προϊόν χωρίς όνομα.');
        foreach (($r['Images'] ?? array()) as $url) {
            $url = self::text($url);
            if (filter_var($url, FILTER_VALIDATE_URL) && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https') $out['images'][] = $url;
        }
        $specs = $r['Specifications'] ?? array();
        if (isset($specs['Name'])) $specs = array($specs);
        foreach ($specs as $k => $v) {
            $out['specifications'][] = is_array($v) ? array('name' => self::text($v['Name'] ?? ''), 'value' => self::text($v['Value'] ?? '')) : array('name' => self::text($k), 'value' => self::text($v));
        }
        $ids = array();
        foreach (self::list_of($r['Variants'] ?? array()) as $v) {
            $id = self::text($v['Id'] ?? '');
            if ($id === '' || isset($ids['id:' . $id])) throw new RuntimeException('Μη έγκυρος ή διπλός κωδικός variant.');
            $ids['id:' . $id] = true;
            $out['variants'][] = array('id' => $id, 'title' => self::text($v['Title'] ?? ''), 'barcode' => self::text($v['Barcodes'] ?? ''), 'price' => self::number($v['Price'] ?? '0'), 'quantity' => self::number($v['Inventory'] ?? '0', true));
        }
        foreach (self::list_of($stock['PO'] ?? array()) as $po) $out['incoming'][] = array('quantity' => self::number($po['Quantity'] ?? '0', true), 'delivery_date' => self::text($po['PODeliveryDate'] ?? $po['PO Delivery Date'] ?? $po['PO Delivery Date '] ?? ''));
        foreach (self::list_of($p['VolumePrice'] ?? array()) as $vp) $out['volume_prices'][] = array('quantity' => self::number($vp['Quantity'] ?? '0', true), 'price' => self::number($vp['PriceExclVAT'] ?? $vp['Price'] ?? '0'));
        return $out;
    }
    public static function write_item($xml, $r) {
        $xml->startElement('item');
        foreach ($r as $key => $value) {
            if (!is_array($value)) { $xml->writeElement($key, $value); continue; }
            $xml->startElement($key);
            $child = array('images' => 'image', 'specifications' => 'specification', 'variants' => 'variant', 'incoming' => 'delivery', 'volume_prices' => 'tier')[$key];
            foreach ($value as $item) {
                if (!is_array($item)) { $xml->writeElement($child, $item); continue; }
                $xml->startElement($child);
                foreach ($item as $k => $v) $xml->writeElement($k, $v);
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->endElement();
    }
    public static function demo($scenario = 'base') {
        $rows = array();
        $names = array('DEMO Laptop 15″', 'DEMO Monitor 27″', 'DEMO Router Wi‑Fi', 'DEMO Keyboard & Mouse', 'DEMO Software License', 'DEMO Workstation');
        foreach ($names as $i => $name) {
            $rows[] = array('SKU' => 'DEMO-LGC-' . str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT), 'Name' => $name,
                'Description' => 'Συνθετικό προϊόν για δοκιμή. Δεν αποτελεί εμπορικό δεδομένο της Logicom.',
                'Manufacturer' => 'DEMO BRAND', 'Category' => $i === 4 ? 'Software' : 'Demo Hardware',
                'Barcode' => '000000000000' . $i, 'Warranty' => '24 Months', 'IsESD' => $i === 4 ? '1' : '0',
                'IsEUItem' => '0', 'Price' => array('PriceExclVAT' => (string) (90 + $i * 40), 'VAT' => '24', 'RecycleTax' => '0.10', 'Currency' => 'EUR'),
                'Inventory' => array('Quantity' => (string) ($i * 3)), 'Images' => array(),
                'Specifications' => array(array('Name' => 'Περιβάλλον', 'Value' => 'DEMO & TEST <μόνο>')));
        }
        $rows[1]['Inventory']['PO'] = array('Quantity' => '20', 'PODeliveryDate' => '20-12-2026');
        $rows[4]['Price'] += array('SpecialPrice' => '200.00', 'StartDate' => '01-11-2026', 'EndDate' => '30-11-2026');
        $rows[5]['Variants'] = array(array('Id' => 'VAR-DEMO-16', 'Title' => '16GB RAM', 'Price' => '1,001.01', 'Inventory' => '6', 'Barcodes' => '0000000000099'));
        if ($scenario === 'changed') {
            $rows[0]['Price']['PriceExclVAT'] = '85.00';
            $rows[1]['Inventory']['Quantity'] = '15';
            array_pop($rows);
            $new = $rows[2]; $new['SKU'] = 'DEMO-LGC-007'; $new['Name'] = 'DEMO Νέο Access Point'; $rows[] = $new;
        }
        return $rows;
    }
}
