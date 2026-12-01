<?php

namespace App\Support\Emf;

use RuntimeException;

/**
 * Minimal CBOR decoder used for WebAuthn attestation and credential keys.
 * It supports the definite-length subset produced by authenticators.
 */
final class CborDecoder
{
    public static function decode(string $data): mixed
    {
        $offset = 0;
        $value = self::decodeAt($data, $offset);

        if ($offset !== strlen($data) && trim(substr($data, $offset)) !== '') {
            // Some attestation objects carry trailing data; ignore it.
        }

        return $value;
    }

    public static function decodeAt(string $data, int &$offset): mixed
    {
        if ($offset >= strlen($data)) {
            throw new RuntimeException('Unexpected end of CBOR data.');
        }

        $initial = ord($data[$offset++]);
        $major = $initial >> 5;
        $additional = $initial & 0x1F;

        if ($additional < 24) {
            $value = $additional;
        } elseif ($additional === 24) {
            $value = ord($data[$offset++]);
        } elseif ($additional === 25) {
            $value = unpack('n', substr($data, $offset, 2))[1];
            $offset += 2;
        } elseif ($additional === 26) {
            $value = unpack('N', substr($data, $offset, 4))[1];
            $offset += 4;
        } elseif ($additional === 27) {
            $value = unpack('J', substr($data, $offset, 8))[1];
            $offset += 8;
        } elseif ($additional === 31) {
            $value = null;
        } else {
            throw new RuntimeException('Unsupported CBOR additional information.');
        }

        return match ($major) {
            0 => $value,
            1 => -1 - (int) $value,
            2 => self::byteString($data, $offset, $value),
            3 => self::textString($data, $offset, $value),
            4 => self::arrayValue($data, $offset, $value),
            5 => self::mapValue($data, $offset, $value),
            6 => self::decodeAt($data, $offset),
            7 => self::simpleValue($additional, $value, $data, $offset),
        };
    }

    private static function byteString(string $data, int &$offset, ?int $length): string
    {
        if ($length === null) {
            $result = '';
            while (true) {
                if ($offset >= strlen($data)) {
                    throw new RuntimeException('Unterminated CBOR byte string.');
                }
                if (ord($data[$offset]) === 0xFF) {
                    $offset++;
                    break;
                }
                $result .= self::decodeAt($data, $offset);
            }

            return $result;
        }

        $result = substr($data, $offset, $length);
        $offset += $length;

        return $result;
    }

    private static function textString(string $data, int &$offset, ?int $length): string
    {
        if ($length === null) {
            $result = '';
            while (true) {
                if ($offset >= strlen($data)) {
                    throw new RuntimeException('Unterminated CBOR text string.');
                }
                if (ord($data[$offset]) === 0xFF) {
                    $offset++;
                    break;
                }
                $result .= self::decodeAt($data, $offset);
            }

            return $result;
        }

        $result = substr($data, $offset, $length);
        $offset += $length;

        return $result;
    }

    /**
     * @return list<mixed>
     */
    private static function arrayValue(string $data, int &$offset, ?int $length): array
    {
        $result = [];
        if ($length === null) {
            while (true) {
                if ($offset >= strlen($data)) {
                    throw new RuntimeException('Unterminated CBOR array.');
                }
                if (ord($data[$offset]) === 0xFF) {
                    $offset++;
                    break;
                }
                $result[] = self::decodeAt($data, $offset);
            }

            return $result;
        }

        for ($i = 0; $i < $length; $i++) {
            $result[] = self::decodeAt($data, $offset);
        }

        return $result;
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function mapValue(string $data, int &$offset, ?int $length): array
    {
        $result = [];
        $readPair = function () use ($data, &$offset, &$result): void {
            $key = self::decodeAt($data, $offset);
            $value = self::decodeAt($data, $offset);
            if (is_int($key) || is_string($key)) {
                $result[$key] = $value;
            }
        };

        if ($length === null) {
            while (true) {
                if ($offset >= strlen($data)) {
                    throw new RuntimeException('Unterminated CBOR map.');
                }
                if (ord($data[$offset]) === 0xFF) {
                    $offset++;
                    break;
                }
                $readPair();
            }

            return $result;
        }

        for ($i = 0; $i < $length; $i++) {
            $readPair();
        }

        return $result;
    }

    private static function simpleValue(int $additional, ?int $value, string $data, int &$offset): mixed
    {
        return match ($additional) {
            20 => false,
            21 => true,
            22 => null,
            25 => self::halfFloat((int) $value),
            26 => unpack('G', pack('N', (int) $value))[1],
            27 => unpack('E', substr($data, $offset - 8, 8))[1],
            default => $value,
        };
    }

    private static function halfFloat(int $bits): float
    {
        $sign = ($bits & 0x8000) ? -1 : 1;
        $exponent = ($bits >> 10) & 0x1F;
        $fraction = $bits & 0x3FF;

        if ($exponent === 0) {
            return $sign * (2 ** -14) * ($fraction / 1024);
        }

        if ($exponent === 31) {
            return $fraction === 0 ? $sign * INF : NAN;
        }

        return $sign * (2 ** ($exponent - 15)) * (1 + $fraction / 1024);
    }
}
