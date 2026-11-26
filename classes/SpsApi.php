<?php
/**
 * Comunicación entre tiendas.
 *
 * 2.0: index.php?fc=module&module=stockpricesync&controller=api&action=X (funciona en PS 9 y en mantenimiento)
 *      Firma HMAC-SHA256 con la misma clave de siempre (no hay que volver a emparejar). La clave no viaja:
 *      solo un identificador (hash corto) y la firma con marca de tiempo (ventana de 5 minutos).
 * 1.x: modules/stockpricesync/api/*.php con la clave en la cabecera X-API-Key (solo para tiendas sin actualizar).
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SpsApi
{
    const PROTOCOL = 2;
    const WINDOW = 300;

    private $baseUrl;
    private $apiKey;

    public function __construct($baseUrl, $apiKey)
    {
        $this->baseUrl = rtrim(trim((string)$baseUrl), '/');
        $this->apiKey = (string)$apiKey;
    }

    public static function keyId($key)
    {
        return Tools::substr(hash('sha256', 'sps|' . $key), 0, 20);
    }

    public static function sign($body, $ts, $key)
    {
        return hash_hmac('sha256', $ts . '|' . $body, (string)$key);
    }

    public static function verify($body, $ts, $sig, $key)
    {
        if (abs(time() - (int)$ts) > self::WINDOW) {
            return false;
        }
        return hash_equals(self::sign($body, $ts, $key), (string)$sig);
    }

    public static function randomKey($bytes = 24)
    {
        if (function_exists('random_bytes')) {
            return bin2hex(random_bytes($bytes));
        }
        if (function_exists('openssl_random_pseudo_bytes')) {
            return bin2hex(openssl_random_pseudo_bytes($bytes));
        }
        return Tools::passwdGen($bytes * 2);
    }

    public static function normalizeUrl($url)
    {
        $url = rtrim(trim((string)$url), '/');
        $url = preg_replace('#/(index\.php.*|modules/stockpricesync.*)$#i', '', $url);
        return $url;
    }

    public function endpoint($action)
    {
        return $this->baseUrl . '/index.php?fc=module&module=stockpricesync&controller=api&action=' . urlencode($action);
    }

    /** ¿La otra tienda tiene la 2.0? → ['version' => '2'|'1'|'', 'error' => …, 'info' => …] */
    public function detectVersion()
    {
        $r = $this->request($this->endpoint('ping'), '{}', array('Content-Type: application/json'), 15);
        if ($r['success'] && isset($r['data']['sps']) && (int)$r['data']['sps'] >= 2) {
            return array('version' => '2', 'error' => null, 'info' => $r['data']);
        }
        if (!empty($r['redirect'])) {
            return array('version' => '', 'error' => $r['error'], 'info' => null);
        }
        if (!empty($r['curl'])) {
            return array('version' => '', 'error' => $r['error'], 'info' => null);
        }
        // ¿1.x? Su test.php responde 405 a GET; probamos por POST con la clave
        $legacy = $this->legacyPost('test.php', array('shop_url' => ''), 15);
        if ($legacy['success'] || (isset($legacy['http_code']) && in_array((int)$legacy['http_code'], array(400, 403)) && is_array($legacy['data']))) {
            return array('version' => '1', 'error' => null, 'info' => $legacy['data']);
        }
        return array(
            'version' => '',
            'error'   => 'La otra tienda no responde como stockpricesync (ni 2.0 ni 1.x). ¿Está instalado y activo el módulo? Detalle: ' . $r['error'],
            'info'    => null,
        );
    }

    public function signedPost($action, array $data, $timeout = 60)
    {
        $body = json_encode($data);
        $ts = time();
        return $this->request($this->endpoint($action), $body, array(
            'Content-Type: application/json',
            'X-SPS-Key-Id: ' . self::keyId($this->apiKey),
            'X-SPS-TS: ' . $ts,
            'X-SPS-Sig: ' . self::sign($body, $ts, $this->apiKey),
        ), $timeout);
    }

    /** Petición al formato 1.x (modules/stockpricesync/api/<file>) */
    public function legacyPost($file, array $data, $timeout = 30)
    {
        $body = json_encode($data);
        return $this->request($this->baseUrl . '/modules/stockpricesync/api/' . $file, $body, array(
            'Content-Type: application/json',
            'X-API-Key: ' . $this->apiKey,
        ), $timeout);
    }

    private function curlOnce($url, $body, array $headers, $timeout, $v4)
    {
        $verify = (bool)Configuration::get('STOCKPRICESYNC_VERIFY_SSL');
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, (int)$timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verify);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verify ? 2 : 0);
        // Sin seguir redirecciones: un POST redirigido llega como GET y sin datos
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_USERAGENT, 'stockpricesync/' . StockPriceSync::MODULE_VERSION . ' PrestaShop/' . _PS_VERSION_);
        if ($v4) {
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        }
        $resp = curl_exec($ch);
        $r = array(
            'body'     => $resp,
            'code'     => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'errno'    => curl_errno($ch),
            'error'    => curl_error($ch),
            'redirect' => defined('CURLINFO_REDIRECT_URL') ? (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL) : '',
        );
        curl_close($ch);
        return $r;
    }

    private function request($url, $body, array $headers, $timeout)
    {
        $out = array('success' => false, 'data' => null, 'error' => null, 'http_code' => 0, 'redirect' => false, 'curl' => false);
        if (!function_exists('curl_init')) {
            $out['error'] = 'Este servidor no tiene la extensión cURL de PHP.';
            $out['curl'] = true;
            return $out;
        }
        $r = $this->curlOnce($url, $body, $headers, $timeout, false);
        // Si el DNS da IPv6 y el servidor no tiene salida IPv6 (o la bloquea), reintentar por IPv4
        if ($r['errno'] && in_array($r['errno'], array(7, 28)) && defined('CURL_IPRESOLVE_V4')) {
            $r = $this->curlOnce($url, $body, $headers, $timeout, true);
        }
        $resp = $r['body'];
        $errno = $r['errno'];
        $err = $r['error'];
        $redirect = $r['redirect'];
        $out['http_code'] = $r['code'];

        if ($errno) {
            $out['curl'] = true;
            $out['error'] = 'No se pudo conectar con ' . $this->baseUrl . ': ' . $err
                . ($errno == 60 ? ' (certificado SSL no válido: corrígelo o desactiva «Verificar SSL» en Ajustes)' : '')
                . ($errno == 28 ? ' (tiempo agotado: la tienda está caída, lenta o un cortafuegos bloquea este servidor)' : '');
            return $out;
        }
        $code = $out['http_code'];
        if ($code >= 300 && $code < 400) {
            $target = $redirect ? self::normalizeUrl($redirect) : '';
            $out['redirect'] = true;
            $out['error'] = 'La tienda ' . $this->baseUrl . ' redirige la petición' . ($target ? ' a ' . $target : '')
                . '. Pon esa dirección exacta (https, con o sin www, subcarpeta) en la conexión.';
            return $out;
        }
        $data = json_decode((string)$resp, true);
        $out['data'] = is_array($data) ? $data : null;
        if ($code < 200 || $code >= 300) {
            if (is_array($data) && (isset($data['error']) || isset($data['message']))) {
                $out['error'] = isset($data['error']) ? $data['error'] : $data['message'];
            } else {
                $txt = trim(preg_replace('/\s+/', ' ', strip_tags((string)$resp)));
                $out['error'] = 'HTTP ' . $code . ($code == 404 ? ' (no existe esa dirección: ¿módulo instalado, URL correcta?)' : '')
                    . ($code == 403 ? ' (acceso prohibido por el servidor)' : '')
                    . ($code >= 500 ? ' (error interno en la otra tienda; mira su registro de PHP)' : '')
                    . ($txt !== '' ? ': ' . Tools::substr($txt, 0, 200) : '');
            }
            return $out;
        }
        if (!is_array($data)) {
            $txt = trim(preg_replace('/\s+/', ' ', strip_tags((string)$resp)));
            $out['error'] = 'La otra tienda no ha devuelto JSON' . ($txt !== '' ? ': ' . Tools::substr($txt, 0, 200) : ' (respuesta vacía)');
            return $out;
        }
        if (isset($data['success']) && !$data['success']) {
            $out['error'] = isset($data['error']) ? $data['error'] : (isset($data['message']) ? $data['message'] : 'La otra tienda devolvió un error sin motivo.');
            return $out;
        }
        $out['success'] = true;
        return $out;
    }
}
