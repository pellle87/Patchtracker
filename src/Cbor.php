<?php
declare(strict_types=1);

/** Minimal CBOR decoder, enough for WebAuthn attestation objects and COSE keys. */
final class Cbor
{
    private string $data;
    private int $pos = 0;

    private function __construct(string $data)
    {
        $this->data = $data;
    }

    public static function decode(string $data): mixed
    {
        $d = new self($data);
        return $d->item(0);
    }

    /** Decodes the first item and returns [value, bytesConsumed]. */
    public static function decodePrefix(string $data): array
    {
        $d = new self($data);
        $v = $d->item(0);
        return [$v, $d->pos];
    }

    private function read(int $n): string
    {
        if ($n < 0 || $this->pos + $n > strlen($this->data)) {
            throw new RuntimeException('CBOR: unexpected end of data');
        }
        $s = substr($this->data, $this->pos, $n);
        $this->pos += $n;
        return $s;
    }

    private function length(int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        return match ($info) {
            24 => ord($this->read(1)),
            25 => unpack('n', $this->read(2))[1],
            26 => unpack('N', $this->read(4))[1],
            27 => (int) unpack('J', $this->read(8))[1],
            default => throw new RuntimeException('CBOR: unsupported length'),
        };
    }

    private function item(int $depth): mixed
    {
        if ($depth > 16) {
            throw new RuntimeException('CBOR: too deeply nested');
        }
        $b = ord($this->read(1));
        $major = $b >> 5;
        $info = $b & 0x1F;
        switch ($major) {
            case 0:
                return $this->length($info);
            case 1:
                return -1 - $this->length($info);
            case 2:
                return $this->read($this->length($info));
            case 3:
                return $this->read($this->length($info));
            case 4:
                $n = $this->length($info);
                if ($n > 10000) {
                    throw new RuntimeException('CBOR: array too large');
                }
                $arr = [];
                for ($i = 0; $i < $n; $i++) {
                    $arr[] = $this->item($depth + 1);
                }
                return $arr;
            case 5:
                $n = $this->length($info);
                if ($n > 10000) {
                    throw new RuntimeException('CBOR: map too large');
                }
                $map = [];
                for ($i = 0; $i < $n; $i++) {
                    $k = $this->item($depth + 1);
                    if (!is_int($k) && !is_string($k)) {
                        throw new RuntimeException('CBOR: unsupported map key');
                    }
                    $map[$k] = $this->item($depth + 1);
                }
                return $map;
            case 6:
                $this->length($info);
                return $this->item($depth + 1);
            case 7:
                return match ($info) {
                    20 => false,
                    21 => true,
                    22, 23 => null,
                    default => throw new RuntimeException('CBOR: unsupported simple value'),
                };
        }
        throw new RuntimeException('CBOR: bad major type');
    }
}
