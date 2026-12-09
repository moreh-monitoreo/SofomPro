<?php

namespace App\Services\Cfdi;

use RuntimeException;

/**
 * Certificado de Sello Digital (CSD) de la SOFOM: el .cer y el .key que entrega el SAT, más la contraseña de la
 * llave. Se configuran en variables de entorno, en base64 (CFDI_CSD_CER_B64, CFDI_CSD_KEY_B64, CFDI_CSD_PASSWORD).
 */
class Csd
{
    public function configured(): bool
    {
        return filled(config('promas.cfdi.csd_cer')) && filled(config('promas.cfdi.csd_key')) && filled(config('promas.cfdi.csd_password'));
    }

    /** El .cer en base64 tal cual (atributo Certificado del comprobante). */
    public function certificateBase64(): string
    {
        return base64_encode($this->cerDer());
    }

    /** Número de certificado de 20 dígitos (atributo NoCertificado). */
    public function number(): string
    {
        $data = openssl_x509_parse($this->certificatePem());
        if (! $data) {
            throw new RuntimeException('El archivo .cer del CSD no es válido.');
        }
        $hex = $data['serialNumberHex'] ?? '';
        // El SAT codifica el número de serie como texto: cada par hexadecimal es un dígito ASCII
        $number = '';
        foreach (str_split(strlen($hex) % 2 ? '0'.$hex : $hex, 2) as $pair) {
            $number .= chr(hexdec($pair));
        }

        return preg_match('/^\d{20}$/', $number) ? $number : $hex;
    }

    /** Sello: firma SHA-256 con RSA de la cadena original, en base64. */
    public function sign(string $originalString): string
    {
        if (! openssl_sign($originalString, $signature, $this->privateKey(), OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('No se pudo sellar el comprobante con el CSD.');
        }

        return base64_encode($signature);
    }

    /** PFX (certificado + llave) que pide FacturaCenter para cancelar; se protege con la misma contraseña del CSD. */
    public function pfx(): string
    {
        if (! openssl_pkcs12_export($this->certificatePem(), $pfx, $this->privateKey(), (string) config('promas.cfdi.csd_password'))) {
            throw new RuntimeException('No se pudo generar el PFX del CSD.');
        }

        return $pfx;
    }

    private function cerDer(): string
    {
        $der = base64_decode((string) config('promas.cfdi.csd_cer'), true);
        if (! $der) {
            throw new RuntimeException('Falta el certificado del CSD (CFDI_CSD_CER_B64).');
        }

        return $der;
    }

    private function certificatePem(): string
    {
        return "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($this->cerDer()), 64, "\n")."-----END CERTIFICATE-----\n";
    }

    private function privateKey(): \OpenSSLAsymmetricKey
    {
        $der = base64_decode((string) config('promas.cfdi.csd_key'), true);
        if (! $der) {
            throw new RuntimeException('Falta la llave privada del CSD (CFDI_CSD_KEY_B64).');
        }
        // El .key del SAT es PKCS#8 cifrado en DER
        $pem = "-----BEGIN ENCRYPTED PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END ENCRYPTED PRIVATE KEY-----\n";
        $key = openssl_pkey_get_private($pem, (string) config('promas.cfdi.csd_password'));
        if (! $key) {
            throw new RuntimeException('No se pudo abrir la llave del CSD: revisa la contraseña (CFDI_CSD_PASSWORD).');
        }

        return $key;
    }
}
