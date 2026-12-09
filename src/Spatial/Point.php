<?php

namespace TheCoder\World\Spatial;

use Illuminate\Support\Facades\DB;

class Point
{
    public ?float $latitude = null;
    public ?float $longitude = null;

    /**
     * Point constructor.
     * @param $latitude
     * @param $longitude
     */
    public function __construct($latitude = null, $longitude = null)
    {
        $this->latitude = $latitude === null ? null : (float)$latitude;
        $this->longitude = $longitude === null ? null : (float)$longitude;
    }

    public function parse($point)
    {
        $point = str_replace(['point(', ')'], '', strtolower($point));
        list($latitude, $longitude) = explode(' ', $point);
        $this->latitude = (float)$latitude;
        $this->longitude = (float)$longitude;
        return $this;
    }

    public function parseBinary($point)
    {
        $coordinates = unpack('x/x/x/x/corder/Ltype/dlat/dlon', (string)$point);
        $this->latitude = isset($coordinates['lat']) ? (float)$coordinates['lat'] : null;
        $this->longitude = isset($coordinates['lon']) ? (float)$coordinates['lon'] : null;
        return $this;
    }

    /**
     * Rebuild from a decoded JSON object, e.g. json_decode(json_encode($point)).
     */
    public function parseStdObject(object $stdObj): static
    {
        $this->latitude = isset($stdObj->latitude) ? (float)$stdObj->latitude : null;
        $this->longitude = isset($stdObj->longitude) ? (float)$stdObj->longitude : null;
        return $this;
    }

    public function toArray(): array
    {
        return [
            'latitude' => $this->latitude,
            'longitude' => $this->longitude
        ];
    }

    public function toJson()
    {
        return json_encode($this->toArray());
    }

    // null means "no coordinate"; 0 is a real one (equator / prime meridian).
    public function isEmpty()
    {
        return $this->latitude === null || $this->longitude === null;
    }

    public function getSqlFromText()
    {
        return $this->isEmpty() ? null : DB::raw(sprintf('ST_GeomFromText("%s")', $this->toWKT()));
    }

    public function __toString()
    {
        if ($this->isEmpty()) {
            return '';
        }
        return $this->toPair();
    }

    public function toPair(): string
    {
        return $this->latitude . ' ' . $this->longitude;
    }

    public function toWKT()
    {
        return sprintf('POINT(%s)', (string)$this);
    }

    public function jsonSerialize()
    {
        return $this->toArray();
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }
}
