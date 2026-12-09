<?php

namespace TheCoder\World\Spatial;

use Illuminate\Support\Facades\DB;

class MultiPolygon
{
    /** @var Polygon[] $polygons */
    public array $polygons;

    public function __construct($polygons = [])
    {
        $this->polygons = $polygons;
    }

    public function parse(string $polygons): static
    {
        $multiPolygon = str_replace(['multipolygon(((', ')))', ')),(('], ['(', ')', ')|('], strtolower($polygons));
        $polygons = explode('|', $multiPolygon);
        foreach ($polygons as $key1 => $polygon) {
            self::addPolygon((new Polygon())->parse($polygon));
        }
        return $this;
    }

    /**
     * Rebuild from a decoded JSON object, e.g. json_decode(json_encode($multiPolygon)).
     */
    public function parseStdObject(object $stdObj): static
    {
        $this->polygons = [];
        foreach ($stdObj->polygons ?? [] as $polygon) {
            $this->addPolygon((new Polygon())->parseStdObject($polygon));
        }
        return $this;
    }

    /**
     * Parse MySQL's internal geometry format: a 4-byte SRID followed by WKB.
     * Coordinates are read in stored order (the package stores "lat lng").
     */
    public function parseBinary(string $binary): static
    {
        $offset = 4; // SRID

        [$littleEndian, $offset] = $this->readByteOrder($binary, $offset);
        [, $offset] = $this->readUInt32($binary, $offset, $littleEndian); // geometry type (6)
        [$polygonCount, $offset] = $this->readUInt32($binary, $offset, $littleEndian);

        for ($p = 0; $p < $polygonCount; $p++) {
            [$polygonLittleEndian, $offset] = $this->readByteOrder($binary, $offset);
            [, $offset] = $this->readUInt32($binary, $offset, $polygonLittleEndian); // geometry type (3)
            [$ringCount, $offset] = $this->readUInt32($binary, $offset, $polygonLittleEndian);

            $polygon = new Polygon();
            for ($r = 0; $r < $ringCount; $r++) {
                [$pointCount, $offset] = $this->readUInt32($binary, $offset, $polygonLittleEndian);
                for ($i = 0; $i < $pointCount; $i++) {
                    $coordinates = unpack($polygonLittleEndian ? 'e2' : 'E2', $binary, $offset);
                    $offset += 16;
                    $polygon->addPoint(new Point($coordinates[1], $coordinates[2]));
                }
            }
            $this->addPolygon($polygon);
        }

        return $this;
    }

    private function readByteOrder(string $binary, int $offset): array
    {
        return [unpack('C', $binary, $offset)[1] === 1, $offset + 1];
    }

    private function readUInt32(string $binary, int $offset, bool $littleEndian): array
    {
        return [unpack($littleEndian ? 'V' : 'N', $binary, $offset)[1], $offset + 4];
    }

    public function toArray(): array
    {
        $multiPolygon = [];
        foreach ($this->polygons as $key1 => $polygon) {
            /** @var Polygon $polygon */
            foreach ($polygon->getPoints() as $key2 => $point) {
                $multiPolygon[$key1][$key2]['lat'] = $point->getLatitude();
                $multiPolygon[$key1][$key2]['lng'] = $point->getLongitude();
            }
        }
        return $multiPolygon;
    }

    /**
     * @param Polygon $polygon
     */
    public function addPolygon(Polygon $polygon): void
    {
        $this->polygons[] = $polygon;
    }

    public function __toString(): string
    {
        return implode(',', array_map(function (Polygon $polygon) {
            return sprintf('(%s)', (string)$polygon);
        }, $this->polygons));
    }

    public function toWKT()
    {
        return sprintf('MULTIPOLYGON(%s)', (string)$this);
    }

    public function getSqlFromText()
    {
        return DB::raw(sprintf('ST_GeomFromText("%s")', $this->toWKT()));
    }
}
