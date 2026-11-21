<?php

declare(strict_types=1);

// Consulta el catastro público del SRI por RUC (razón social, dirección del establecimiento matriz, régimen y
// obligado a llevar contabilidad). Es el mismo servicio público que usa el programa de escritorio. Nunca lanza:
// si el SRI no responde o bloquea la petición desde el servidor, devuelve null y el portal cae al directorio global.

if (!defined('FX_PORTAL')) { http_response_code(403); exit('Prohibido'); }

const SRI_CATASTRO = 'https://srienlinea.sri.gob.ec/sri-catastro-sujeto-servicio-internet/rest';

function sri_limpio($s): string { return trim(preg_replace('/\s+/', ' ', (string)($s ?? ''))); }

function sri_pedir_json(string $url) {
  if (!function_exists('curl_init')) return null;
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 7,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS => 2,
    CURLOPT_HTTPHEADER => [
      'Accept: application/json, text/plain, */*',
      'Accept-Language: es-EC,es;q=0.9',
      'Referer: https://srienlinea.sri.gob.ec/sri-en-linea/',
      'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36',
    ],
  ]);
  $txt = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if ($txt === false || $code >= 400) return null;
  $txt = ltrim((string)$txt);
  if ($txt === '' || ($txt[0] !== '[' && $txt[0] !== '{')) return null;
  $d = json_decode($txt, true);
  return is_array($d) ? $d : null;
}

// "PICHINCHA / QUITO / IÑAQUITO / AV. AMAZONAS N36-152" -> "AV. AMAZONAS N36-152, IÑAQUITO, QUITO, PICHINCHA".
function sri_direccion_legible(string $d): string {
  $partes = array_values(array_filter(array_map('sri_limpio', explode('/', sri_limpio($d))), fn($x) => $x !== ''));
  if (count($partes) < 2) return sri_limpio($d);
  $calle = sri_limpio(implode(' ', array_slice($partes, 3)));
  if ($calle === '') $calle = $partes[count($partes) - 1];
  $resto = array_reverse(array_slice($partes, 0, min(3, count($partes) - 1)));
  return implode(', ', array_values(array_filter(array_merge([$calle], $resto), fn($x) => $x !== '')));
}

function sri_elegir_establecimiento($lista): ?array {
  if (!is_array($lista) || !$lista) return null;
  $abiertos = array_values(array_filter($lista, fn($e) => is_array($e) && strtoupper((string)($e['estado'] ?? '')) === 'ABIERTO'));
  $base = $abiertos ?: array_values(array_filter($lista, 'is_array'));
  if (!$base) return null;
  foreach ($base as $e) if (strtoupper((string)($e['matriz'] ?? '')) === 'SI') return $e;
  usort($base, fn($a, $b) => strcmp((string)($a['numeroEstablecimiento'] ?? ''), (string)($b['numeroEstablecimiento'] ?? '')));
  return $base[0] ?? null;
}

// Devuelve un arreglo con razón social, dirección, régimen, obligado a contabilidad, etc., o null si el SRI no responde.
function sri_catastro_ruc(string $ruc): ?array {
  $ruc = preg_replace('/\D/', '', $ruc);
  if (strlen($ruc) !== 13) return null;
  $datos = sri_pedir_json(SRI_CATASTRO . '/ConsolidadoContribuyente/obtenerPorNumerosRuc?&ruc=' . $ruc);
  $c = null;
  if (is_array($datos)) $c = (isset($datos[0]) && is_array($datos[0])) ? $datos[0] : $datos;
  if (!is_array($c) || sri_limpio($c['razonSocial'] ?? '') === '') return null;
  $est = sri_elegir_establecimiento(sri_pedir_json(SRI_CATASTRO . '/Establecimiento/consultarPorNumeroRuc?numeroRuc=' . $ruc));
  return [
    'ruc' => $ruc,
    'nombre' => mb_strtoupper(sri_limpio($c['razonSocial']), 'UTF-8'),
    'nombreComercial' => $est ? sri_limpio($est['nombreFantasiaComercial'] ?? '') : '',
    'direccion' => $est ? sri_direccion_legible((string)($est['direccionCompleta'] ?? '')) : '',
    'estado' => mb_strtoupper(sri_limpio($c['estadoContribuyenteRuc'] ?? ''), 'UTF-8'),
    'tipoContribuyente' => sri_limpio($c['tipoContribuyente'] ?? ''),
    'regimen' => sri_limpio($c['regimen'] ?? ''),
    'obligadoContabilidad' => strtoupper(sri_limpio($c['obligadoLlevarContabilidad'] ?? '')) === 'SI',
    'agenteRetencion' => strtoupper(sri_limpio($c['agenteRetencion'] ?? '')) === 'SI',
    'contribuyenteEspecial' => strtoupper(sri_limpio($c['contribuyenteEspecial'] ?? '')) === 'SI',
  ];
}
