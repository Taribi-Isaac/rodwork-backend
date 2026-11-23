<?php

namespace App\Support;

/**
 * Pure geodesy helpers for coverage matching and approximate distance.
 */
final class GeoMath
{
    private const EARTH_RADIUS_M = 6371000.0;

    /**
     * Haversine distance in meters between two WGS84 points.
     */
    public static function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $φ1 = deg2rad($lat1);
        $φ2 = deg2rad($lat2);
        $Δφ = deg2rad($lat2 - $lat1);
        $Δλ = deg2rad($lng2 - $lng1);

        $a = sin($Δφ / 2) ** 2 + cos($φ1) * cos($φ2) * sin($Δλ / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return self::EARTH_RADIUS_M * $c;
    }

    /**
     * Approximate distance in km, rounded to nearest 0.1 km.
     */
    public static function approximateDistanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $km = self::haversineMeters($lat1, $lng1, $lat2, $lng2) / 1000.0;

        return round($km, 1);
    }

    /**
     * Ray-casting point-in-polygon. Vertices are list of [lat, lng] or {lat,lng}.
     *
     * @param  list<array{lat?: float, lng?: float}|array{0: float, 1: float}>  $vertices
     */
    public static function pointInPolygon(float $lat, float $lng, array $vertices): bool
    {
        $ring = [];
        foreach ($vertices as $v) {
            if (isset($v['lat'], $v['lng'])) {
                $ring[] = [(float) $v['lat'], (float) $v['lng']];
            } elseif (isset($v[0], $v[1])) {
                $ring[] = [(float) $v[0], (float) $v[1]];
            }
        }

        $n = count($ring);
        if ($n < 3) {
            return false;
        }

        $inside = false;
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            $yi = $ring[$i][0];
            $xi = $ring[$i][1];
            $yj = $ring[$j][0];
            $xj = $ring[$j][1];

            $intersect = (($yi > $lat) !== ($yj > $lat))
                && ($lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi);

            if ($intersect) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /**
     * Simple average centroid of polygon vertices.
     *
     * @param  list<array{lat?: float, lng?: float}|array{0: float, 1: float}>  $vertices
     * @return array{lat: float, lng: float}|null
     */
    public static function polygonCentroid(array $vertices): ?array
    {
        $latSum = 0.0;
        $lngSum = 0.0;
        $count = 0;

        foreach ($vertices as $v) {
            if (isset($v['lat'], $v['lng'])) {
                $latSum += (float) $v['lat'];
                $lngSum += (float) $v['lng'];
                $count++;
            } elseif (isset($v[0], $v[1])) {
                $latSum += (float) $v[0];
                $lngSum += (float) $v[1];
                $count++;
            }
        }

        if ($count === 0) {
            return null;
        }

        return [
            'lat' => $latSum / $count,
            'lng' => $lngSum / $count,
        ];
    }

    /**
     * @return array{minLat: float, maxLat: float, minLng: float, maxLng: float}
     */
    public static function boundingBox(float $lat, float $lng, float $radiusKm): array
    {
        $deltaLat = $radiusKm / 111.0;
        $cosLat = cos(deg2rad($lat));
        $deltaLng = $cosLat == 0.0 ? 180.0 : $radiusKm / (111.0 * abs($cosLat));

        return [
            'minLat' => $lat - $deltaLat,
            'maxLat' => $lat + $deltaLat,
            'minLng' => $lng - $deltaLng,
            'maxLng' => $lng + $deltaLng,
        ];
    }
}
