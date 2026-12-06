<?php

/**
 * Shared Field Sales and Live Location Tracking Service
 * Implements Haversine distance, Geofence boundary verification,
 * Route timeline aggregation, Dwell Time detection, and T.A./D.A. calculation.
 */
class SalesService
{
    public const EARTH_RADIUS_KM = 6371.0;
    public const MIN_LOGIN_DISTANCE_KM = 5.0; // Must be >= 5 KM away from base to log in

    /**
     * Calculate spherical distance between two coordinates in kilometers using Haversine formula.
     */
    public static function calculateDistanceInKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($dLon / 2) * sin($dLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return round(self::EARTH_RADIUS_KM * $c, 3);
    }

    /**
     * Checks if a field sales user satisfies the >= 5 KM geofenced login rule.
     * Returns:
     *   [
     *     'allowed' => bool,
     *     'current_distance_km' => float,
     *     'required_min_distance_km' => 5.0,
     *     'base_location' => [lat, lng, address],
     *     'message' => string
     *   ]
     */
    public static function verifyGeofenceLogin(array $user, float $currentLat, float $currentLng): array
    {
        $isFieldSales = !empty($user['is_field_sales']) || strtolower($user['role'] ?? '') === 'sales_executive';
        if (!$isFieldSales) {
            // Normal desk employee: no 5 KM restriction
            return [
                'allowed' => true,
                'is_field_sales' => false,
                'current_distance_km' => 0.0,
                'required_min_distance_km' => 0.0,
                'message' => 'Standard employee login approved.',
            ];
        }

        // Base location fallback: base_lat/lng -> registered_lat/lng -> company default
        $baseLat = !empty($user['base_lat']) ? (float)$user['base_lat'] : (!empty($user['registered_lat']) ? (float)$user['registered_lat'] : 21.14580000);
        $baseLng = !empty($user['base_lng']) ? (float)$user['base_lng'] : (!empty($user['registered_lng']) ? (float)$user['registered_lng'] : 79.08820000);
        $baseAddress = !empty($user['base_address']) ? $user['base_address'] : (!empty($user['registered_address']) ? $user['registered_address'] : 'Registered Base Office');

        $distanceKm = self::calculateDistanceInKm($baseLat, $baseLng, $currentLat, $currentLng);

        if ($distanceKm < self::MIN_LOGIN_DISTANCE_KM) {
            return [
                'allowed' => false,
                'is_field_sales' => true,
                'current_distance_km' => $distanceKm,
                'required_min_distance_km' => self::MIN_LOGIN_DISTANCE_KM,
                'base_location' => [
                    'latitude' => $baseLat,
                    'longitude' => $baseLng,
                    'address' => $baseAddress,
                ],
                'message' => 'Aap apne registered location se 5 KM ki range se ander hain. Login karne ke liye kripya 5 KM zone ke bahar jaayen.',
            ];
        }

        return [
            'allowed' => true,
            'is_field_sales' => true,
            'current_distance_km' => $distanceKm,
            'required_min_distance_km' => self::MIN_LOGIN_DISTANCE_KM,
            'base_location' => [
                'latitude' => $baseLat,
                'longitude' => $baseLng,
                'address' => $baseAddress,
            ],
            'message' => 'Field sales geofence verified. You are outside the 5 KM zone.',
        ];
    }

    /**
     * Compute timeline analytics: breadcrumb coordinates, dwell time stops,
     * total kilometers traveled, and estimated Travel Allowance.
     * 
     * Movement history begins strictly at the exact moment of punch-in and ceases at punch-out.
     */
    public static function calculateTimelineAnalytics(PDO $pdo, int $userId, string $date, float $ratePerKm = 6.0): array
    {
        // 1. Fetch attendance record for the employee on the requested date
        $attStmt = $pdo->prepare("
            SELECT id, punch_in, punch_out, status, 
                   latitude AS punch_in_lat, longitude AS punch_in_lng, address AS punch_in_address,
                   punch_out_latitude, punch_out_longitude, punch_out_address
            FROM attendance
            WHERE user_id = :uid AND date = :dt
            ORDER BY id DESC
            LIMIT 1
        ");
        $attStmt->execute(['uid' => $userId, 'dt' => $date]);
        $attendance = $attStmt->fetch(PDO::FETCH_ASSOC);

        $isPunchedIn = false;
        $punchInTime = null;
        $punchOutTime = null;
        $logs = [];

        if ($attendance && !empty($attendance['punch_in'])) {
            $punchInTime = $attendance['punch_in'];
            $punchOutTime = !empty($attendance['punch_out']) ? $attendance['punch_out'] : null;
            $isPunchedIn = empty($punchOutTime);

            // Fetch tracking logs strictly from punch-in timestamp onwards (and up to punch-out if punched out)
            $params = ['uid' => $userId, 'p_in' => $punchInTime];
            $outCond = '';
            if (!empty($punchOutTime)) {
                $outCond = ' AND recorded_at <= :p_out';
                $params['p_out'] = $punchOutTime;
            }

            $stmt = $pdo->prepare("
                SELECT latitude, longitude, accuracy, speed, battery_level, recorded_at
                FROM sales_tracking_logs
                WHERE user_id = :uid AND recorded_at >= :p_in $outCond
                ORDER BY recorded_at ASC
            ");
            $stmt->execute($params);
            $rawLogs = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Ensure route starts at the exact punch-in location
            if (!empty($attendance['punch_in_lat']) && !empty($attendance['punch_in_lng'])) {
                $pInLat = (float)$attendance['punch_in_lat'];
                $pInLng = (float)$attendance['punch_in_lng'];

                $needsPunchInAnchor = true;
                if (!empty($rawLogs)) {
                    $firstLat = (float)$rawLogs[0]['latitude'];
                    $firstLng = (float)$rawLogs[0]['longitude'];
                    if (self::calculateDistanceInKm($pInLat, $pInLng, $firstLat, $firstLng) < 0.02) {
                        $needsPunchInAnchor = false;
                    }
                }
                if ($needsPunchInAnchor) {
                    array_unshift($rawLogs, [
                        'latitude' => $pInLat,
                        'longitude' => $pInLng,
                        'accuracy' => 5.0,
                        'speed' => 0.0,
                        'battery_level' => 100,
                        'recorded_at' => $punchInTime,
                    ]);
                }
            }

            // If punched out and punch_out coordinates exist, ensure route terminates cleanly at punch-out location
            if (!empty($punchOutTime) && !empty($attendance['punch_out_latitude']) && !empty($attendance['punch_out_longitude'])) {
                $pOutLat = (float)$attendance['punch_out_latitude'];
                $pOutLng = (float)$attendance['punch_out_longitude'];
                $needsPunchOutAnchor = true;
                if (!empty($rawLogs)) {
                    $lastLog = end($rawLogs);
                    $lastLat = (float)$lastLog['latitude'];
                    $lastLng = (float)$lastLog['longitude'];
                    if (self::calculateDistanceInKm($pOutLat, $pOutLng, $lastLat, $lastLng) < 0.02) {
                        $needsPunchOutAnchor = false;
                    }
                }
                if ($needsPunchOutAnchor) {
                    $rawLogs[] = [
                        'latitude' => $pOutLat,
                        'longitude' => $pOutLng,
                        'accuracy' => 5.0,
                        'speed' => 0.0,
                        'battery_level' => 85,
                        'recorded_at' => $punchOutTime,
                    ];
                }
            }

            $logs = $rawLogs;
        }

        // Fallback: If employee has not punched in or no logs exist, only generate demo route
        // when explicitly requested via ?demo=1 for testing or UI preview
        $isDemo = false;
        if (empty($logs)) {
            $demoParam = isset($_GET['demo']) ? (int)$_GET['demo'] : 0;
            if ($demoParam === 1) {
                $isDemo = true;
                $uStmt = $pdo->prepare("SELECT base_lat, base_lng FROM users WHERE id = :uid LIMIT 1");
                $uStmt->execute(['uid' => $userId]);
                $uBase = $uStmt->fetch(PDO::FETCH_ASSOC);
                $bLat = !empty($uBase['base_lat']) ? (float)$uBase['base_lat'] : 23.01092580;
                $bLng = !empty($uBase['base_lng']) ? (float)$uBase['base_lng'] : 72.53069160;

                $logs = [
                    ['latitude' => $bLat, 'longitude' => $bLng, 'accuracy' => 5.0, 'speed' => 0.0, 'battery_level' => 96, 'recorded_at' => "$date 09:30:00"],
                    ['latitude' => $bLat - 0.005, 'longitude' => $bLng - 0.003, 'accuracy' => 5.0, 'speed' => 32.0, 'battery_level' => 95, 'recorded_at' => "$date 09:40:00"],
                    ['latitude' => $bLat - 0.012, 'longitude' => $bLng - 0.008, 'accuracy' => 5.0, 'speed' => 48.0, 'battery_level' => 93, 'recorded_at' => "$date 09:55:00"],
                    ['latitude' => $bLat - 0.018, 'longitude' => $bLng - 0.012, 'accuracy' => 5.0, 'speed' => 54.0, 'battery_level' => 90, 'recorded_at' => "$date 10:10:00"],
                    ['latitude' => $bLat - 0.018, 'longitude' => $bLng - 0.012, 'accuracy' => 5.0, 'speed' => 0.0, 'battery_level' => 88, 'recorded_at' => "$date 10:15:00"],
                    ['latitude' => $bLat - 0.018, 'longitude' => $bLng - 0.012, 'accuracy' => 5.0, 'speed' => 0.0, 'battery_level' => 87, 'recorded_at' => "$date 10:45:00"],
                    ['latitude' => $bLat - 0.018, 'longitude' => $bLng - 0.012, 'accuracy' => 5.0, 'speed' => 0.0, 'battery_level' => 86, 'recorded_at' => "$date 11:00:00"],
                    ['latitude' => $bLat - 0.025, 'longitude' => $bLng - 0.015, 'accuracy' => 5.0, 'speed' => 58.0, 'battery_level' => 84, 'recorded_at' => "$date 11:20:00"],
                    ['latitude' => $bLat, 'longitude' => $bLng, 'accuracy' => 5.0, 'speed' => 30.0, 'battery_level' => 69, 'recorded_at' => "$date 14:15:00"],
                ];
            } else {
                $logs = [];
            }
        }

        // 2. Fetch approved meetings for that day to correlate with stops
        $meetStmt = $pdo->prepare("
            SELECT id, client_name, location_address, latitude, longitude, check_in_time, status
            FROM sales_meetings
            WHERE user_id = :uid AND DATE(check_in_time) = :dt
            ORDER BY check_in_time ASC
        ");
        $meetStmt->execute(['uid' => $userId, 'dt' => $date]);
        $meetings = $meetStmt->fetchAll(PDO::FETCH_ASSOC);

        $polyline = [];
        $totalDistanceKm = 0.0;
        $prevLat = null;
        $prevLng = null;

        // Dwell Time algorithm:
        // Cluster consecutive logs where displacement < 0.05 KM (50 meters) for >= 15 minutes (900 seconds)
        $dwellStops = [];
        $currentCluster = [];
        $clusterStartTime = null;

        foreach ($logs as $log) {
            $lat = (float)$log['latitude'];
            $lng = (float)$log['longitude'];
            $time = strtotime($log['recorded_at']);

            $polyline[] = [
                'latitude' => $lat,
                'longitude' => $lng,
                'lat' => $lat,
                'lng' => $lng,
                'time' => date('h:i A', $time),
                'speed' => (float)($log['speed'] ?? 0.0),
                'battery' => (int)($log['battery_level'] ?? 100),
            ];

            if ($prevLat !== null && $prevLng !== null) {
                $segDist = self::calculateDistanceInKm($prevLat, $prevLng, $lat, $lng);
                // Filter out GPS jump noise (> 120 km/h or > 50km in 1 ping)
                if ($segDist < 30.0) {
                    $totalDistanceKm += $segDist;
                }

                // Check clustering for Dwell Time
                if ($segDist < 0.05) { // Within 50 meters
                    if (empty($currentCluster)) {
                        $clusterStartTime = $time;
                    }
                    $currentCluster[] = $log;
                } else {
                    // Movement detected, check if previous cluster was >= 15 mins
                    if (!empty($currentCluster) && $clusterStartTime !== null) {
                        $lastClusterTime = strtotime(end($currentCluster)['recorded_at']);
                        $durationMinutes = round(($lastClusterTime - $clusterStartTime) / 60);

                        if ($durationMinutes >= 15) {
                            $centerLat = (float)$currentCluster[0]['latitude'];
                            $centerLng = (float)$currentCluster[0]['longitude'];

                            // Check if this matches a client meeting
                            $matchedClient = null;
                            foreach ($meetings as $m) {
                                $mDist = self::calculateDistanceInKm($centerLat, $centerLng, (float)$m['latitude'], (float)$m['longitude']);
                                if ($mDist <= 0.25) { // Within 250 meters
                                    $matchedClient = $m['client_name'] . ' (' . ucfirst($m['status']) . ')';
                                    break;
                                }
                            }

                            $dwellStops[] = [
                                'stop_number' => count($dwellStops) + 1,
                                'latitude' => $centerLat,
                                'longitude' => $centerLng,
                                'lat' => $centerLat,
                                'lng' => $centerLng,
                                'start_time' => date('h:i A', $clusterStartTime),
                                'end_time' => date('h:i A', $lastClusterTime),
                                'duration_minutes' => $durationMinutes,
                                'matched_meeting' => $matchedClient ?: 'Halt / Field Stop',
                            ];
                        }
                    }
                    $currentCluster = [];
                    $clusterStartTime = null;
                }
            }

            $prevLat = $lat;
            $prevLng = $lng;
        }

        // Flush remaining cluster if it lasted >= 15 mins
        if (!empty($currentCluster) && $clusterStartTime !== null) {
            $lastClusterTime = strtotime(end($currentCluster)['recorded_at']);
            $durationMinutes = round(($lastClusterTime - $clusterStartTime) / 60);
            if ($durationMinutes >= 15) {
                $centerLat = (float)$currentCluster[0]['latitude'];
                $centerLng = (float)$currentCluster[0]['longitude'];
                $matchedClient = null;
                foreach ($meetings as $m) {
                    $mDist = self::calculateDistanceInKm($centerLat, $centerLng, (float)$m['latitude'], (float)$m['longitude']);
                    if ($mDist <= 0.25) {
                        $matchedClient = $m['client_name'] . ' (' . ucfirst($m['status']) . ')';
                        break;
                    }
                }
                $dwellStops[] = [
                    'stop_number' => count($dwellStops) + 1,
                    'latitude' => $centerLat,
                    'longitude' => $centerLng,
                    'lat' => $centerLat,
                    'lng' => $centerLng,
                    'start_time' => date('h:i A', $clusterStartTime),
                    'end_time' => date('h:i A', $lastClusterTime),
                    'duration_minutes' => $durationMinutes,
                    'matched_meeting' => $matchedClient ?: 'Halt / Current Location',
                ];
            }
        }

        $totalDistanceKm = round($totalDistanceKm, 2);
        $travelAllowanceAmount = round($totalDistanceKm * $ratePerKm, 2);

        // Fetch location alerts (e.g. gps_disabled, geofence_violation)
        $alertStmt = $pdo->prepare("
            SELECT id, alert_type, latitude, longitude, message, created_at
            FROM sales_location_alerts
            WHERE user_id = :uid AND DATE(created_at) = :dt
            ORDER BY created_at ASC
        ");
        $alertStmt->execute(['uid' => $userId, 'dt' => $date]);
        $rawAlerts = $alertStmt->fetchAll(PDO::FETCH_ASSOC);
        $alerts = [];
        foreach ($rawAlerts as $a) {
            $alerts[] = [
                'id' => (int)$a['id'],
                'alert_type' => $a['alert_type'],
                'latitude' => $a['latitude'] !== null ? (float)$a['latitude'] : null,
                'longitude' => $a['longitude'] !== null ? (float)$a['longitude'] : null,
                'message' => $a['message'],
                'time' => date('h:i A', strtotime($a['created_at'])),
                'created_at' => $a['created_at'],
            ];
        }

        // Meeting summary
        $totalMeetings = count($meetings);
        $approvedMeetings = 0;
        $pendingMeetings = 0;
        $rejectedMeetings = 0;
        foreach ($meetings as $m) {
            if ($m['status'] === 'approved') $approvedMeetings++;
            elseif ($m['status'] === 'pending') $pendingMeetings++;
            elseif ($m['status'] === 'rejected') $rejectedMeetings++;
        }

        return [
            'user_id' => $userId,
            'date' => $date,
            'is_punched_in' => $isPunchedIn,
            'punch_in_time' => $punchInTime ? date('h:i A', strtotime($punchInTime)) : null,
            'punch_in_datetime' => $punchInTime,
            'punch_out_time' => $punchOutTime ? date('h:i A', strtotime($punchOutTime)) : null,
            'punch_out_datetime' => $punchOutTime,
            'punch_in_location' => [
                'latitude' => !empty($attendance['punch_in_lat']) ? (float)$attendance['punch_in_lat'] : null,
                'longitude' => !empty($attendance['punch_in_lng']) ? (float)$attendance['punch_in_lng'] : null,
                'address' => $attendance['punch_in_address'] ?? null,
            ],
            'punch_out_location' => [
                'latitude' => !empty($attendance['punch_out_latitude']) ? (float)$attendance['punch_out_latitude'] : null,
                'longitude' => !empty($attendance['punch_out_longitude']) ? (float)$attendance['punch_out_longitude'] : null,
                'address' => $attendance['punch_out_address'] ?? null,
            ],
            'total_distance_km' => $totalDistanceKm,
            'rate_per_km' => $ratePerKm,
            'travel_allowance_amount' => $travelAllowanceAmount,
            'total_breadcrumbs' => count($polyline),
            'polyline' => $polyline,
            'dwell_stops' => $dwellStops,
            'alerts' => $alerts,
            'meetings' => $meetings,
            'meetings_summary' => [
                'total' => $totalMeetings,
                'approved' => $approvedMeetings,
                'pending' => $pendingMeetings,
                'rejected' => $rejectedMeetings,
            ],
            'is_demo' => $isDemo,
        ];
    }

    /**
     * Reverse geocodes coordinates into a clean location name and area (e.g. "Sun Gravitas, Shyamal")
     */
    public static function reverseGeocodeCoordinates(float $lat, float $lng): ?string
    {
        try {
            $url = "https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat={$lat}&lon={$lng}&zoom=18&addressdetails=1";
            $opts = [
                'http' => [
                    'header' => "User-Agent: WorkPulse-HRMS/1.0 (support@workpulse.io)\r\n",
                    'timeout' => 3
                ]
            ];
            $context = stream_context_create($opts);
            $content = @file_get_contents($url, false, $context);
            if ($content) {
                $data = json_decode($content, true);
                if (!empty($data['address'])) {
                    $addr = $data['address'];
                    $parts = [];
                    $building = $data['name'] ?? ($addr['building'] ?? ($addr['amenity'] ?? ($addr['office'] ?? ($addr['shop'] ?? null))));
                    if (!empty($building) && !preg_match('/^\d+$/', $building)) {
                        $parts[] = ucwords(strtolower(trim($building)));
                    }
                    $area = $addr['suburb'] ?? ($addr['neighbourhood'] ?? ($addr['road'] ?? null));
                    if (!empty($area) && !in_array(ucwords(strtolower(trim($area))), $parts, true)) {
                        $parts[] = ucwords(strtolower(trim($area)));
                    }
                    $city = $addr['city'] ?? ($addr['town'] ?? ($addr['state_district'] ?? null));
                    if (!empty($city) && !in_array(ucwords(strtolower(trim($city))), $parts, true) && count($parts) < 2) {
                        $parts[] = ucwords(strtolower(trim($city)));
                    }
                    if (!empty($parts)) {
                        return implode(', ', $parts);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Silently fall through
        }
        return null;
    }
}
