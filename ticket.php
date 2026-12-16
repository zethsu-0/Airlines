<?php
// ticket.php
session_start();

if (empty($_SESSION['acc_id'])) {
    header('Location: index.php');
    exit;
}

$require_login = true;
// db_connect.php only defines the lazy $conn proxy now (no eager
// connection / die at include time); each $conn->query() below connects
// on first use. Wrap the first query so a down DB degrades to the
// "IATA load error" comment instead of a fatal.
include('config/db_connect.php');

$studentId = (int) ($_SESSION['student_id'] ?? $_SESSION['acc_id']);

// =======================
// IATA DATA
// =======================

$iataData = [];

$sql = "SELECT IATACode, AirportName, City, CountryRegion FROM airports ORDER BY IATACode ASC";
if ($result = $conn->query($sql)) {
    while ($row = $result->fetch_assoc()) {
        $code = isset($row['IATACode']) ? trim($row['IATACode']) : '';
        if ($code === '') continue;
        $iataData[] = [
            'code'    => $code,
            'name'    => $row['AirportName'] ?? '',
            'city'    => $row['City'] ?? '',
            'country' => $row['CountryRegion'] ?? ''
        ];
    }
    $result->free();
} else {
    echo "<!-- IATA load error: " . htmlspecialchars($conn->error) . " -->";
}

$iataList = [];
$iataMap  = [];
foreach ($iataData as $it) {
    if (!empty($it['code'])) {
        $iataList[$it['code']] = $it['name'];
        $iataMap[$it['code']]  = [
            'name'    => $it['name'],
            'city'    => $it['city'],
            'country' => $it['country']
        ];
    }
}

function format_airport_display($code, $iataMap) {
    $code = trim(strtoupper((string)$code));
    if ($code === '') return '';
    $parts = [];
    if (!empty($iataMap[$code]['city']))    $parts[] = trim($iataMap[$code]['city']);
    if (!empty($iataMap[$code]['country'])) $parts[] = trim($iataMap[$code]['country']);
    if (!empty($iataMap[$code]['name']))    $parts[] = trim($iataMap[$code]['name']);
    if (count($parts) > 0) return implode(', ', $parts);
    return $code;
}

function airport_prompt_text($code, $iataMap) {
    $code = strtoupper(trim((string)$code));
    if ($code === '' || !isset($iataMap[$code])) {
        return $code ?: '---';
    }

    $info = $iataMap[$code];
    $parts = [];

    // Match quizmaker: NAME then CITY, no country, all caps, separated by " - "
    if (!empty($info['name'])) {
        $parts[] = strtoupper($info['name']);
    }
    if (!empty($info['city'])) {
        $parts[] = strtoupper($info['city']);
    }

    if (count($parts) > 0) {
        return implode(' - ', $parts);
    }

    return $code;
}

// >>> NEW: friendly label for assistance codes
function human_assist_label($code) {
    $code = strtoupper(trim((string)$code));
    switch ($code) {
        case 'WHEELCHAIR':
            return 'Wheelchair Assistance';
        case 'VISION_HEARING':
            return 'Vision/Hearing Impairment';
        case 'MOBILITY':
            return 'Reduced Mobility';
        case 'MEDICAL':
            return 'Medical Assistance';
        case 'OTHER':
            return 'Other / Special Handling';
        default:
            return $code;
    }
}

// =======================
// QUIZ LOADER (public_id or numeric id)
// =======================

$descObj       = null;
$quiz          = null;
$quizId        = null;        // internal numeric id
$quizPublicId  = null;        // public_id (string)
$quizInputType = 'airport-code'; // default; overridden by DB input_type

// Read ?id= from URL (can be public_id or numeric id)
$idRaw = isset($_GET['id']) ? trim((string)$_GET['id']) : '';

if ($idRaw !== '') {
    // sanitize for public_id candidate (letters & digits only)
    $publicIdCandidate = preg_replace('/[^A-Za-z0-9]/', '', $idRaw);
    // numeric fallback if all digits
    $numericId = ctype_digit($publicIdCandidate) ? (int)$publicIdCandidate : 0;

    // 1) Try lookup by public_id
    $sqlPub = "
        SELECT 
            id,
            public_id,
            title,
            `from` AS section,
            `to`   AS audience,
            duration,
            quiz_code AS code,
            input_type
        FROM quizzes
        WHERE public_id = ?
        LIMIT 1
    ";
    $qStmt = $conn->prepare($sqlPub);
    if ($qStmt) {
        $qStmt->bind_param('s', $publicIdCandidate);
        $qStmt->execute();
        $qres = $qStmt->get_result();
        $quiz = $qres->fetch_assoc();
        $qStmt->close();
    }

    // 2) If not found by public_id and looks numeric, try by id
    if (!$quiz && $numericId > 0) {
        $sqlId = "
            SELECT 
                id,
                public_id,
                title,
                `from` AS section,
                `to`   AS audience,
                duration,
                quiz_code AS code,
                input_type
            FROM quizzes
            WHERE id = ?
            LIMIT 1
        ";
        $qStmt = $conn->prepare($sqlId);
        if ($qStmt) {
            $qStmt->bind_param('i', $numericId);
            $qStmt->execute();
            $qres = $qStmt->get_result();
            $quiz = $qres->fetch_assoc();
            $qStmt->close();
        }
    }
}

// If still no quiz Ã¢â€ â€™ 404
if (!$quiz) {
    http_response_code(404);
    echo "Quiz not found or you do not have access to it.";
    exit;
}

// Normalize quiz IDs / type
$quizId        = (int)$quiz['id'];                 // internal numeric id
$quizPublicId  = $quiz['public_id'] ?? null;       // may be null for old rows
$quizInputType = !empty($quiz['input_type']) ? $quiz['input_type'] : 'airport-code';

// =======================
// LOAD QUIZ ITEMS (legs_json + assistance_json + legacy ROUND-TRIP)
// =======================

$items = [];

// Detect if quiz_items has legs_json column
// Detect if quiz_items has legs_json / assistance_json columns
$hasLegsJson   = false;
$hasAssistJson = false;

$colCheck = $conn->query("SHOW COLUMNS FROM `quiz_items` LIKE 'legs_json'");
if ($colCheck && $colCheck->num_rows > 0) {
    $hasLegsJson = true;
}

$colCheck2 = $conn->query("SHOW COLUMNS FROM `quiz_items` LIKE 'assistance_json'");
if ($colCheck2 && $colCheck2->num_rows > 0) {
    $hasAssistJson = true;
}

// Build SELECT query including legs_json / assistance_json if available
if ($hasLegsJson && $hasAssistJson) {
    $itemSql = "
      SELECT
        id,
        adults, children, infants,
        flight_type,
        origin_iata AS origin,
        destination_iata AS destination,
        departure_date AS departure,
        return_date,
        flight_number,
        seats,
        travel_class,
        legs_json,
        assistance_json
      FROM quiz_items
      WHERE quiz_id = ?
      ORDER BY item_index ASC, id ASC
    ";
} elseif ($hasLegsJson && !$hasAssistJson) {
    $itemSql = "
      SELECT
        id,
        adults, children, infants,
        flight_type,
        origin_iata AS origin,
        destination_iata AS destination,
        departure_date AS departure,
        return_date,
        flight_number,
        seats,
        travel_class,
        legs_json,
        NULL AS assistance_json
      FROM quiz_items
      WHERE quiz_id = ?
      ORDER BY item_index ASC, id ASC
    ";
} elseif (!$hasLegsJson && $hasAssistJson) {
    $itemSql = "
      SELECT
        id,
        adults, children, infants,
        flight_type,
        origin_iata AS origin,
        destination_iata AS destination,
        departure_date AS departure,
        return_date,
        flight_number,
        seats,
        travel_class,
        NULL AS legs_json,
        assistance_json
      FROM quiz_items
      WHERE quiz_id = ?
      ORDER BY item_index ASC, id ASC
    ";
} else {
    $itemSql = "
      SELECT
        id,
        adults, children, infants,
        flight_type,
        origin_iata AS origin,
        destination_iata AS destination,
        departure_date AS departure,
        return_date,
        flight_number,
        seats,
        travel_class,
        NULL AS legs_json,
        NULL AS assistance_json
      FROM quiz_items
      WHERE quiz_id = ?
      ORDER BY item_index ASC, id ASC
    ";
}

$stmt = $conn->prepare($itemSql);
if ($stmt) {
    $stmt->bind_param('i', $quizId);
    $stmt->execute();
    $res = $stmt->get_result();

    while ($r = $res->fetch_assoc()) {

        // Normalize numeric fields
        $r['adults']   = (int)($r['adults'] ?? 0);
        $r['children'] = (int)($r['children'] ?? 0);
        $r['infants']  = (int)($r['infants'] ?? 0);

        // Normalize travel class
        $r['travel_class'] = strtoupper(trim($r['travel_class'] ?? 'ECONOMY'));

        // ---------------------------
        // TRY PARSING legs_json FIRST
        // ---------------------------
        $legs = [];
        if (!empty($r['legs_json'])) {
            $decoded = json_decode($r['legs_json'], true);
            if (is_array($decoded) && count($decoded) > 0) {
                foreach ($decoded as $lg) {
                    $legs[] = [
                        'origin'      => strtoupper(trim($lg['origin'] ?? '')),
                        'destination' => strtoupper(trim($lg['destination'] ?? '')),
                        'date'        => trim($lg['date'] ?? '')
                    ];
                }
            }
        }

        // ---------------------------------------------
        // LEGACY FALLBACK Ã¢â‚¬â€ build legs from old columns
        // ---------------------------------------------
        if (count($legs) === 0) {

            $legacy_origin = strtoupper(trim($r['origin'] ?? ''));
            $legacy_dest   = strtoupper(trim($r['destination'] ?? ''));
            $legacy_depart = trim($r['departure'] ?? '');
            $legacy_return = trim($r['return_date'] ?? '');
            $rowFlightType = strtoupper(trim($r['flight_type'] ?? 'ONE-WAY'));

            // Always add outbound leg
            $legs[] = [
                'origin'      => $legacy_origin,
                'destination' => $legacy_dest,
                'date'        => $legacy_depart
            ];

            // If ROUND-TRIP and return_date exists, add return leg
            if ($rowFlightType === 'ROUND-TRIP' && $legacy_return !== '') {
                $legs[] = [
                    'origin'      => $legacy_dest,
                    'destination' => $legacy_origin,
                    'date'        => $legacy_return
                ];
            }
        }

        // Attach legs back to row
        $r['legs'] = $legs;

        // ---------- NEW: decode assistance_json (robust) ----------
          $assistList = [];

          if (!empty($r['assistance_json'])) {
              $decodedA = json_decode($r['assistance_json'], true);

              if (json_last_error() !== JSON_ERROR_NONE) {
                  // Optional: log error for debugging
                  error_log('assistance_json decode error for quiz_item '.$r['id'].': '.json_last_error_msg().' RAW: '.$r['assistance_json']);
              } elseif (is_array($decodedA)) {

                  // Case 1: wrapped like { "assistances": [ ... ] }
                  if (isset($decodedA['assistances']) && is_array($decodedA['assistances'])) {
                      $decodedA = $decodedA['assistances'];
                  }

                  // Case 2: a single object { "passenger":1, "type":"..." }
                  $isAssoc = array_keys($decodedA) !== range(0, count($decodedA) - 1);
                  if ($isAssoc && isset($decodedA['passenger'])) {
                      $decodedA = [$decodedA];
                  }

                  // Now $decodedA should be an array of assistance objects
                  foreach ($decodedA as $a) {
                      if (!is_array($a)) continue;

                      $paxNum = isset($a['passenger']) ? (int)$a['passenger'] : null;
                      $atype  = isset($a['type']) ? trim((string)$a['type']) : '';

                      if ($paxNum !== null && $paxNum > 0 && $atype !== '') {
                          $assistList[] = [
                              'passenger' => $paxNum,
                              'type'      => $atype, // or human_assist_label($atype)
                          ];
                      }
                  }
              }
          }

          $r['assist'] = $assistList;

        $items[] = $r;
    }
    $stmt->close();
}

// =====================================================
// BUILD REFORMATTED STUDENT PROMPT (MULTI-CITY FORMAT)
// =====================================================

// helper: check if exactly 2 legs and true roundtrip (AÃ¢â€ â€™B, BÃ¢â€ â€™A)
function is_true_roundtrip_for_legs($legs) {
    if (!is_array($legs) || count($legs) !== 2) return false;
    $l0 = $legs[0]; 
    $l1 = $legs[1];
    if (empty($l0['origin']) || empty($l0['destination']) || empty($l1['origin']) || empty($l1['destination'])) {
        return false;
    }
    return ($l0['origin'] === $l1['destination'] && $l0['destination'] === $l1['origin']);
}

// aggregate totals & segments
$totalAdults      = 0;
$totalChildren    = 0;
$totalInfants     = 0;
$allSegments      = [];
$classes          = [];
$anyTrueRoundTrip = false;
$totalLegs        = 0;

// >>> NEW: collect all assistance definitions
$allAssistances   = [];

// use quizInputType we normalized above
$inputType = $quizInputType ?? 'airport-code';

foreach ($items as $it) {
    $totalAdults   += max(0, (int)($it['adults'] ?? 0));
    $totalChildren += max(0, (int)($it['children'] ?? 0));
    $totalInfants  += max(0, (int)($it['infants'] ?? 0));

    $tc = strtoupper(trim($it['travel_class'] ?? 'ECONOMY'));
    if ($tc !== '') $classes[$tc] = true;

    $legs = $it['legs'] ?? [];
    if (!is_array($legs)) $legs = [];

    if (is_true_roundtrip_for_legs($legs)) {
        $anyTrueRoundTrip = true;
    }

    foreach ($legs as $lg) {
        $org  = strtoupper(trim($lg['origin'] ?? ''));
        $dst  = strtoupper(trim($lg['destination'] ?? ''));
        $date = trim($lg['date'] ?? '');
        $allSegments[] = ['origin' => $org, 'destination' => $dst, 'date' => $date];
        $totalLegs++;
    }

    // >>> NEW: aggregate assistance info
    if (!empty($it['assist']) && is_array($it['assist'])) {
        foreach ($it['assist'] as $a) {
            $p = isset($a['passenger']) ? (int)$a['passenger'] : null;
            $t = isset($a['type']) ? trim($a['type']) : '';
            if ($p !== null && $p > 0 && $t !== '') {
                $allAssistances[] = [
                    'passenger' => $p,
                    'type'      => $t
                ];
            }
        }
    }
}

// Determine overall flight type
$overallFlightType = 'ONE-WAY';
if ($anyTrueRoundTrip && $totalLegs === 2 && count($items) === 1) {
    $overallFlightType = 'ROUND-TRIP';
} elseif ($totalLegs > 1) {
    $overallFlightType = 'MULTI-CITY';
}

// Build "Class of Service" display:
$classList = array_keys($classes);
$classOfService = '';
if (count($classList) === 1) {
    $classOfService = strtoupper($classList[0]);
    if (stripos($classOfService, 'CLASS') === false) {
        $classOfService .= ' CLASS';
    }
} elseif (count($classList) > 1) {
    $classOfService = implode(', ', array_map('strtoupper', $classList));
} else {
    $classOfService = 'ECONOMY CLASS';
}

// Build the description text as a situation-style sentence
$adultCount   = max(0, $totalAdults);
$childCount   = max(0, $totalChildren);
$infantCount  = max(0, $totalInfants);
$totalPax     = $adultCount + $childCount + $infantCount;

// Passenger phrase
$passengerParts = [];
if ($adultCount > 0) {
    $passengerParts[] = $adultCount . ' adult' . ($adultCount > 1 ? 's' : '');
}
if ($childCount > 0) {
    $passengerParts[] = $childCount . ' child' . ($childCount > 1 ? 'ren' : '');
}
if ($infantCount > 0) {
    $passengerParts[] = $infantCount . ' infant' . ($infantCount > 1 ? 's' : '');
}
$passengerPhrase = 'a single passenger';
if ($totalPax > 1) {
    $passengerPhrase = $totalPax . ' passengers';
}
if (!empty($passengerParts)) {
    $passengerPhrase .= ' (' . implode(', ', $passengerParts) . ')';
}

// Flight type phrase
$ftLower = strtolower($overallFlightType);
if ($ftLower === 'round-trip') {
    $flightTypePhrase = 'a round-trip journey';
} elseif ($ftLower === 'multi-city') {
    $flightTypePhrase = 'a multi-city itinerary';
} else {
    $flightTypePhrase = 'a one-way trip';
}

// Segment phrase
$routePhrase = 'no route specified';
if (count($allSegments) > 0) {
    $segmentStrings = [];
    $i = 1;
    foreach ($allSegments as $seg) {
        $org = $seg['origin'] ?: '---';
        $dst = $seg['destination'] ?: '---';
        $date = trim($seg['date'] ?? '');
        if ($date !== '') {
            $segmentStrings[] = "Flight {$i} from {$org} to {$dst} on {$date}";
        } else {
            $segmentStrings[] = "Flight {$i} from {$org} to {$dst}";
        }
        $i++;
    }

    if (count($segmentStrings) === 1) {
        $routePhrase = $segmentStrings[0];
    } else {
        // join with commas and "and" for the last segment
        $last = array_pop($segmentStrings);
        $routePhrase = implode(', ', $segmentStrings) . ' and ' . $last;
    }
}

// Class of service sentence
$classSentence = "All flights are booked in {$classOfService}.";

// Instruction depends on quiz input type (code vs airport name)
if ($inputType === 'airport-code') {
    $instructionSentence = "Based on this information, enter the correct three-letter IATA code for each city pair in the correct order.";
} else {
    $instructionSentence = "Based on this information, enter the correct airport / city name for each city pair in the correct order.";
}

// Final narrative description
$descriptionText =
    "You are assisting {$passengerPhrase} on {$flightTypePhrase}. " .
    "The itinerary consists of {$routePhrase}. " .
    "{$classSentence} ";

// firstDeadline & expected_answer
$firstDeadline = '';
foreach ($items as $it) {
    foreach (($it['legs'] ?? []) as $lg) {
        if (!empty($lg['date'])) {
            if ($firstDeadline === '' || strtotime($lg['date']) < strtotime($firstDeadline)) {
                $firstDeadline = $lg['date'];
            }
        }
    }
}

$firstDestination = null;
if (!empty($items) && !empty($items[0]['legs']) && !empty($items[0]['legs'][0])) {
    $dst = strtoupper(trim($items[0]['legs'][0]['destination'] ?? ''));
    if ($dst !== '') {
        if ($inputType === 'airport-code') {
            // student will enter IATA code
            $firstDestination = $dst;
        } else {
            // student will enter airport name/city
            $firstDestination = $dst ? airport_prompt_text($dst, $iataMap) : null;
        }
    }
}

// Final descObj used in your HTML
$descObj = [
    'description'     => $descriptionText,
    'flight_type'     => $overallFlightType,
    'passengers'      => [
        'adults'   => $adultCount,
        'children' => $childCount,
        'infants'  => $infantCount,
    ],
    'segments'        => $allSegments, // array of ['origin','destination','date']
    'class_of_service'=> $classOfService,
    'instruction'     => $instructionSentence,
    'itemsCount'      => count($items),
    'firstDeadline'   => $firstDeadline ?: '',
    'expected_answer' => $firstDestination ?: null,
    // >>> NEW: pass assistance list to the prompt
    'assistances'     => $allAssistances
];


// =======================
// POST / VALIDATION
// =======================

$origin       = strtoupper(trim($_POST['origin'] ?? ''));
$destination  = strtoupper(trim($_POST['destination'] ?? ''));
$flight_date  = trim($_POST['flight_date'] ?? '');
$flight_type  = $_POST['flight_type'] ?? 'ONE-WAY';
$return_date  = trim($_POST['return_date'] ?? '');
$errors       = [];

// (rest of your file below is unchanged Ã¢â‚¬â€œ JS + HTML, except for the new
//  Ã¢â‚¬Å“Special assistanceÃ¢â‚¬Â section in the PROMPT markup)

// -------------- existing POST handler, JS, HTML etc. --------------

// If this is the AJAX validation call from "Confirm Booking"
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['ajax_validate'])
    && $_POST['ajax_validate'] == '1'
) {
    // Make sure nothing else is printed before JSON
    if (ob_get_length()) {
        ob_clean();
    }
    header('Content-Type: application/json; charset=utf-8');

    $errors = [];

    // Use the quiz input type we already computed above
    $inputType = $quizInputType ?? 'airport-code';

    // ---- Origin validation ----
    if ($origin === '') {
        $errors['origin'] = 'Origin is required.';
    } elseif ($inputType === 'airport-code' && !preg_match('/^[A-Z]{3}$/', $origin)) {
        $errors['origin'] = 'Origin must be 3 uppercase letters.';
    }

    // ---- Destination validation ----
    if ($destination === '') {
        $errors['destination'] = 'Destination is required.';
    } elseif ($inputType === 'airport-code' && !preg_match('/^[A-Z]{3}$/', $destination)) {
        $errors['destination'] = 'Destination must be 3 uppercase letters.';
    }

    if ($origin !== '' && $destination !== '' && $origin === $destination) {
        $errors['destination'] = 'Origin and destination cannot be the same.';
    }

    // ---- Dates ----
    $flight_type = strtoupper(trim((string)$flight_type));
    if (!in_array($flight_type, ['ONE-WAY', 'ROUND-TRIP', 'MULTI-CITY'], true)) {
        $flight_type = 'ONE-WAY';
    }

    // departure
    if ($flight_date === '') {
        $errors['flight_date'] = 'Departure date is required.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $flight_date)) {
        $errors['flight_date'] = 'Invalid departure date (YYYY-MM-DD).';
    } else {
        $dObj = DateTime::createFromFormat('Y-m-d', $flight_date);
        if (!$dObj || $dObj->format('Y-m-d') !== $flight_date) {
            $errors['flight_date'] = 'Departure date is invalid.';
        }
    }

    // return date only if ROUND-TRIP
    if ($flight_type === 'ROUND-TRIP') {
        if ($return_date === '') {
            $errors['return_date'] = 'Return date is required for round-trip flights.';
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $return_date)) {
            $errors['return_date'] = 'Invalid return date (YYYY-MM-DD).';
        } else {
            $rObj = DateTime::createFromFormat('Y-m-d', $return_date);
            if (!$rObj || $rObj->format('Y-m-d') !== $return_date) {
                $errors['return_date'] = 'Return date is invalid.';
            } elseif (isset($dObj) && $rObj < $dObj) {
                $errors['return_date'] = 'Return date cannot be before departure date.';
            }
        }
    }

    if (!empty($errors)) {
        echo json_encode([
            'ok'     => false,
            'errors' => $errors,
        ]);
        exit;
    }

    // Success: send back the flight object used by buildSummaryAndOpen()
    echo json_encode([
        'ok'     => true,
        'errors' => new stdClass(),
        'flight' => [
            'origin'       => $origin,
            'destination'  => $destination,
            'flight_date'  => $flight_date,
            'return_date'  => $return_date,
            'flight_type'  => $flight_type,
        ],
    ]);
    exit;
}


?>
<?php include('templates/header.php'); ?>

<style>
/* ============================================================
   Ticket booking workspace
   Uses shared tokens from css/app.css. Page-specific only.
   ============================================================ */
.ticket-page {
  flex: 1 0 auto;
  padding: 34px 0 70px;
}

.ticket-page-head {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 18px;
  flex-wrap: wrap;
  margin-bottom: 22px;
}
.ticket-page-head h1 {
  font-size: clamp(1.9rem, 3.4vw, 2.55rem);
  font-weight: 800;
  letter-spacing: -0.03em;
  margin: 4px 0 8px;
}
.ticket-page-head p {
  margin: 0;
  color: var(--muted);
  max-width: 640px;
  font-size: 0.94rem;
}
.ticket-head-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.ticket-head-chips .chip .material-icons {
  font-size: 15px;
  color: var(--brand-2);
}

/* ---------- Prompt / student briefing ---------- */
.prompt-card {
  margin: 0 0 22px;
  position: relative;
  z-index: 5;
}
.prompt-card > .card,
.prompt-panel {
  background: linear-gradient(180deg, rgba(11, 17, 36, 0.98), rgba(10, 22, 26, 0.98));
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  box-shadow: var(--shadow);
  padding: 24px 26px;
  text-align: left;
}
.prompt-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 16px;
}
.prompt-head-title {
  display: flex;
  align-items: center;
  gap: 12px;
}
.prompt-icon {
  width: 42px;
  height: 42px;
  border-radius: 13px;
  display: grid;
  place-items: center;
  background: var(--grad-soft);
  border: 1px solid rgba(43, 123, 187, 0.28);
  color: var(--brand-2);
  flex-shrink: 0;
}
.prompt-head h2 {
  margin: 0;
  font-size: 1.12rem;
  font-weight: 700;
}
.prompt-status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  border-radius: 999px;
  background: rgba(52, 211, 153, 0.1);
  border: 1px solid rgba(52, 211, 153, 0.28);
  color: #6ee7b7;
  font-size: 0.7rem;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
}
.prompt-status .material-icons { font-size: 14px; }

.prompt-layout {
  display: grid;
  gap: 16px;
}
.prompt-description-text {
  color: var(--text-soft);
  font-size: 0.96rem;
  line-height: 1.75;
  margin: 0;
}
.prompt-meta-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}
.prompt-meta-row .prompt-chip {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 7px 12px;
  border-radius: 999px;
  background: var(--surface-2);
  border: 1px solid var(--border);
  color: var(--text);
  font-size: 0.78rem;
}
.prompt-meta-row .prompt-chip > .material-icons {
  font-size: 16px;
  color: var(--brand-2);
}
.prompt-chip-label {
  color: var(--muted);
  font-size: 0.63rem;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
}
.prompt-chip-value {
  font-weight: 700;
  color: #fff;
}
.prompt-assist-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: inline-flex;
  flex-wrap: wrap;
  gap: 8px;
}
.prompt-sections {
  display: grid;
  grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
  gap: 16px;
  align-items: start;
}
.prompt-section-title {
  font-size: 0.66rem;
  font-weight: 700;
  letter-spacing: 0.18em;
  text-transform: uppercase;
  color: var(--brand-2);
  margin-bottom: 8px;
}
.prompt-segment-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 8px;
  max-height: 220px;
  overflow-y: auto;
}
.prompt-segment-item {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 12px;
  background: rgba(11, 17, 36, 0.62);
  border: 1px solid var(--border);
}
.prompt-segment-bullet {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  margin-top: 6px;
  flex-shrink: 0;
  background: var(--brand-2);
  box-shadow: 0 0 0 4px rgba(43, 123, 187, 0.12);
}
.prompt-segment-route {
  font-weight: 700;
  color: #fff;
  font-size: 0.86rem;
  letter-spacing: 0.01em;
}
.prompt-segment-date {
  color: var(--muted);
  font-size: 0.75rem;
  margin-top: 2px;
}
.prompt-instruction {
  border-radius: 14px;
  border: 1px dashed rgba(43, 123, 187, 0.38);
  background: rgba(43, 123, 187, 0.07);
  color: var(--text-soft);
  font-size: 0.86rem;
  line-height: 1.65;
  padding: 12px 14px;
}
.student-prompt-empty {
  color: var(--muted);
  padding: 10px 2px;
  font-size: 0.9rem;
}

/* Compact sticky briefing */
.prompt-card.is-stuck {
  position: fixed;
  top: var(--header-h);
  left: 0;
  right: 0;
  width: 100%;
  z-index: 55;
  margin: 0;
  padding: 0 12px;
}
.prompt-card.is-stuck > .card,
.prompt-card.is-stuck .prompt-panel {
  border-radius: 0 0 18px 18px;
  padding: 12px 18px;
  border-top: 0;
  background: linear-gradient(180deg, rgba(11, 17, 36, 0.98), rgba(10, 22, 26, 0.98));
  box-shadow: 0 18px 40px -16px rgba(0, 0, 0, 0.85);
}
.prompt-card.is-stuck .prompt-head,
.prompt-card.is-stuck .prompt-description-text,
.prompt-card.is-stuck .prompt-meta-row,
.prompt-card.is-stuck .prompt-instruction,
.prompt-card.is-stuck .prompt-sections > div:last-child,
.prompt-card.is-stuck .prompt-sections > div > .prompt-section-title {
  display: none;
}
.prompt-card.is-stuck .prompt-layout { grid-template-columns: 1fr; gap: 10px; }
.prompt-card.is-stuck .prompt-sections { display: block; }
.prompt-card.is-stuck .prompt-segment-list {
  display: flex;
  gap: 8px;
  max-height: none;
  overflow-x: auto;
  padding-bottom: 2px;
}
.prompt-card.is-stuck .prompt-segment-item {
  flex: 0 0 auto;
  padding: 6px 10px;
  background: var(--surface-2);
}

/* ---------- Flight configuration card ---------- */
.flight-config { margin-bottom: 22px; }
.flight-card { padding: 24px 26px; }
.panel-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 14px;
  flex-wrap: wrap;
  margin-bottom: 18px;
}
.panel-head h2 {
  margin: 0 0 4px;
  font-size: 1.16rem;
  font-weight: 700;
}
.panel-head p {
  margin: 0;
  color: var(--muted);
  font-size: 0.86rem;
}
.flight-type-wrap { margin-bottom: 18px; }
.flight-type-label {
  display: block;
  font-size: 0.68rem;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: var(--muted);
  margin-bottom: 8px;
}

.route-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px 16px;
  align-items: start;
}
.route-dates { display: contents; }
.route-grid .input-field { margin-bottom: 2px; }
.route-grid .error-text { min-height: 14px; }
.field-hint {
  display: block;
  font-size: 0.72rem;
  color: var(--muted-2);
  margin: 4px 2px 0;
}

/* Multi-city itinerary builder */
.multi-city-panel {
  margin-top: 6px;
  padding: 16px 16px 12px;
  border-radius: 16px;
  background: rgba(11, 17, 36, 0.55);
  border: 1px solid var(--border);
}
.multi-city-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 12px;
}
.multi-city-head strong {
  display: block;
  font-size: 0.96rem;
  color: var(--text);
}
.multi-city-head .btn-ghost { min-height: 38px; padding: 7px 14px; font-size: 0.8rem; }
.multi-city-panel .small-note { margin: 2px 2px 0; }

#multiLegsWrap .leg-row {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: flex-end;
  background: rgba(15, 29, 56, 0.78);
  border: 1px solid var(--border);
  border-radius: 14px;
  padding: 12px 14px 6px;
  margin-bottom: 10px !important;
  position: relative;
}
#multiLegsWrap .leg-row .input-field { margin-bottom: 4px; }
#multiLegsWrap .leg-field { flex: 1 1 190px; min-width: 0; }
#multiLegsWrap .leg-field-date { flex: 0 0 190px; }
#multiLegsWrap .leg-remove-wrap { flex: 0 0 44px; display: flex; justify-content: flex-end; }
#multiLegsWrap .leg-row .remove-leg {
  width: 44px;
  height: 46px;
  padding: 0;
  border-radius: 12px;
  border: 1px solid rgba(248, 113, 113, 0.3);
  background: rgba(248, 113, 113, 0.08);
  color: #fca5a5 !important;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  transition: background 0.16s ease, border-color 0.16s ease, color 0.16s ease;
}
#multiLegsWrap .leg-row .remove-leg:hover {
  background: rgba(248, 113, 113, 0.18);
  border-color: rgba(248, 113, 113, 0.5);
  color: #fff !important;
}
#multiLegsWrap .leg-row .remove-leg .material-icons { font-size: 19px; }

/* ---------- Passenger cards ---------- */
.booking-card { padding: 24px 26px; }
#ticketContainer { display: grid; gap: 14px; }
.ticket-card {
  position: relative;
  background: linear-gradient(180deg, rgba(15, 44, 89, 0.42), rgba(11, 17, 36, 0.9));
  border: 1px solid var(--border);
  border-left: 3px solid var(--brand-2);
  border-radius: 18px;
  padding: 18px 20px 14px;
  box-shadow: var(--shadow-sm);
  transition: border-color 0.16s ease, box-shadow 0.16s ease;
}
.ticket-card:hover {
  border-color: var(--border-strong);
  border-left-color: var(--brand-2);
}
.ticket-card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 8px;
  padding-right: 44px;
}
.counter {
  font-size: 0.76rem;
  font-weight: 800;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: var(--brand-2);
}
.ticket-tag {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 0.66rem;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: var(--muted);
}
.ticket-tag .material-icons { font-size: 14px; }
.remove-btn {
  position: absolute;
  top: 14px;
  right: 14px;
  width: 34px;
  height: 34px;
  padding: 0;
  border-radius: 10px;
  border: 1px solid rgba(248, 113, 113, 0.3);
  background: rgba(248, 113, 113, 0.08);
  color: #fca5a5;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  transition: background 0.16s ease, color 0.16s ease, border-color 0.16s ease;
}
.remove-btn:hover {
  background: rgba(248, 113, 113, 0.18);
  border-color: rgba(248, 113, 113, 0.5);
  color: #fff;
}
.remove-btn .material-icons { font-size: 18px; }

.ticket-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 2px 16px;
}
.ticket-grid .span-2 { grid-column: span 2; }
.ticket-grid .input-field { margin-bottom: 2px; }
.ticket-grid.seat-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.ticket-row-two {
  display: grid;
  grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
  gap: 16px;
  align-items: start;
  margin: 4px 0 10px;
  padding: 12px 0 4px;
  border-top: 1px solid var(--border);
}
.ticket-group .field-title { margin-bottom: 8px; }
.choice-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 16px;
  min-height: 34px;
  align-items: center;
}
.pwd-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  min-height: 34px;
}
.impairment-field {
  max-width: 260px;
  min-height: 42px;
  padding-top: 9px;
  padding-bottom: 9px;
  font-size: 0.84rem;
}

/* Custom radio / checkbox */
.custom-radio-inline,
.custom-checkbox-inline {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  position: relative;
  cursor: pointer;
  color: var(--text-soft);
  user-select: none;
  font-size: 0.84rem;
  font-weight: 500;
}
.custom-radio-inline input,
.custom-checkbox-inline input {
  position: absolute;
  opacity: 0;
  width: 1px;
  height: 1px;
  pointer-events: none;
  accent-color: var(--brand);
}
.checkmark {
  width: 18px;
  height: 18px;
  border-radius: 50%;
  border: 2px solid rgba(43, 123, 187, 0.42);
  background: rgba(11, 17, 36, 0.6);
  display: inline-grid;
  place-items: center;
  flex-shrink: 0;
  transition: border-color 0.15s ease, background 0.15s ease, box-shadow 0.15s ease;
}
.custom-checkbox-inline .checkmark { border-radius: 6px; }
.custom-radio-inline input:checked + .checkmark,
.custom-checkbox-inline input:checked + .checkmark {
  border-color: transparent;
  background: var(--grad);
  box-shadow: 0 0 0 4px rgba(43, 123, 187, 0.12);
}
.custom-radio-inline input:checked + .checkmark::after {
  content: "";
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #fff;
}
.custom-checkbox-inline input:checked + .checkmark::after {
  content: "";
  width: 8px;
  height: 4px;
  border-left: 2px solid #fff;
  border-bottom: 2px solid #fff;
  transform: rotate(-45deg) translate(1px, -1px);
}
.custom-radio-inline input:focus-visible + .checkmark,
.custom-checkbox-inline input:focus-visible + .checkmark {
  outline: 2px solid var(--brand-2);
  outline-offset: 2px;
}

/* Seat-class dropdown */
.input-field .dropdown { position: relative; }
.input-field .material-icons.prefix ~ .dropdown input { padding-left: 42px; }
.seat-options.dropdown-content {
  position: absolute;
  left: 0;
  right: 0;
  top: calc(100% + 6px);
  z-index: 30;
  margin: 0;
  padding: 6px;
  list-style: none;
  border-radius: 12px;
  background: #0F1D3A;
  border: 1px solid var(--border-strong);
  box-shadow: var(--shadow);
  display: none;
}
.seat-options.dropdown-content.block { display: block; }
.seat-options.dropdown-content.hidden { display: none !important; }
.seat-options li a {
  display: block;
  padding: 9px 12px;
  border-radius: 8px;
  color: var(--text-soft) !important;
  font-size: 0.87rem;
  font-weight: 600;
  text-decoration: none;
}
.seat-options li a:hover { background: var(--surface-3); color: #fff !important; }

/* Bottom actions */
.passenger-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  margin-top: 16px;
  padding-top: 16px;
  border-top: 1px solid var(--border);
}
.add-passenger-btn { min-height: 42px; padding: 9px 16px; font-size: 0.84rem; }
.form-actions {
  display: flex;
  justify-content: flex-end;
  margin-top: 18px;
}

/* ---------- Summary modal ---------- */
#summaryModal { width: min(640px, calc(100vw - 32px)); }
#summaryModal .modal-content { padding: 26px 28px 18px; }
#summaryModal h4 { font-size: 1.3rem; margin-bottom: 12px; }
.summary-note {
  display: flex;
  gap: 10px;
  align-items: flex-start;
  padding: 12px 14px;
  border-radius: 12px;
  background: rgba(43, 123, 187, 0.07);
  border: 1px solid rgba(43, 123, 187, 0.25);
  color: var(--text-soft);
  font-size: 0.82rem;
  line-height: 1.55;
  margin-bottom: 14px;
}
.summary-note .material-icons { font-size: 18px; color: var(--brand-2); margin-top: 2px; }
.summary-note strong { display: block; color: #fff; margin-bottom: 2px; }
.summary-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
  margin-bottom: 16px;
}
.summary-item {
  padding: 10px 12px;
  border-radius: 12px;
  background: var(--surface-2);
  border: 1px solid var(--border);
}
.summary-item span {
  display: block;
  font-size: 0.62rem;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: var(--muted);
  margin-bottom: 2px;
}
.summary-item strong { color: #fff; font-size: 0.9rem; word-break: break-word; }
.summary-passengers { display: grid; gap: 10px; margin-top: 6px; }
.summary-passenger {
  padding: 12px 14px;
  border-radius: 12px;
  background: rgba(11, 17, 36, 0.6);
  border: 1px solid var(--border);
}
.summary-passenger h5 {
  margin: 0 0 8px;
  font-size: 0.8rem;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  color: var(--brand-2);
}
.summary-passenger-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 6px 14px;
  font-size: 0.82rem;
  color: var(--text-soft);
}
.summary-passenger-grid b { color: var(--muted); font-weight: 600; }
.summary-error {
  color: #fca5a5;
  font-size: 0.84rem;
  margin-top: 12px;
}
.summary-divider { border: 0; border-top: 1px solid var(--border); margin: 14px 0; }

/* ---------- Seat picker modal ---------- */
#seatPickerModal { width: min(900px, calc(100vw - 32px)); }
#seatPickerModal .modal-content { padding: 24px 26px 8px; }
.seat-modal-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 6px;
}
.seat-modal-head h4 { margin: 0; font-size: 1.25rem; }
.seat-legend-note {
  color: var(--muted);
  font-size: 0.82rem;
  margin: 0 0 14px;
}
#seatPickerModal .legend {
  margin: 10px 0;
  justify-content: flex-start;
  padding: 0 4px;
}
#seatPickerModal .legend .box.cabin-first { background: rgba(43, 123, 187, 0.7); border-color: transparent; }
#seatPickerModal .legend .box.cabin-business { background: rgba(251, 146, 60, 0.7); border-color: transparent; }
#seatPickerModal .legend .box.cabin-premium { background: rgba(139, 92, 246, 0.7); border-color: transparent; }
#seatPickerModal .legend .box.cabin-economy { background: rgba(52, 211, 153, 0.7); border-color: transparent; }
#seatPickerModal .selection-summary {
  padding: 10px 4px 4px;
  margin-top: 6px;
}
#seatPickerModal .seat-map-wrapper { padding-bottom: 2px; }
#seatPickerModal .modal-footer { padding: 14px 24px; }

/* ---------- Responsive ---------- */
@media (max-width: 980px) {
  .route-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .route-dates { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px 16px; grid-column: 1 / -1; }
  .ticket-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .ticket-row-two { grid-template-columns: 1fr; gap: 12px; }
  .prompt-sections { grid-template-columns: 1fr; }
}
@media (max-width: 640px) {
  .ticket-page { padding-top: 24px; }
  .prompt-card > .card,
  .prompt-panel,
  .flight-card,
  .booking-card { padding: 18px 16px; }
  .prompt-card.is-stuck { padding: 0 8px; }
  .prompt-card.is-stuck > .card,
  .prompt-card.is-stuck .prompt-panel { padding: 10px 12px; }
  .route-grid,
  .route-dates,
  .ticket-grid,
  .ticket-grid.seat-grid,
  .summary-grid,
  .summary-passenger-grid { grid-template-columns: 1fr; }
  .ticket-grid .span-2 { grid-column: auto; }
  #multiLegsWrap .leg-field,
  #multiLegsWrap .leg-field-date,
  #multiLegsWrap .leg-remove-wrap { flex: 1 1 100%; }
  #multiLegsWrap .leg-remove-wrap { justify-content: flex-end; }
  .pwd-controls { align-items: flex-start; flex-direction: column; }
  .impairment-field { max-width: 100%; width: 100%; }
  .passenger-toolbar { align-items: stretch; flex-direction: column; }
  .add-passenger-btn { width: 100%; }
  .form-actions { justify-content: stretch; }
  .form-actions .btn { width: 100%; }
  #summaryModal .modal-content,
  #seatPickerModal .modal-content { padding: 20px 16px 10px; }
  #seatPickerModal .modal-footer { padding: 12px 16px; }
}
</style>

<main class="ticket-page">
  <div class="container">
    <div class="ticket-page-head">
      <div>
        <span class="section-kicker"><i class="material-icons" style="font-size:15px;vertical-align:-2px;">flight_takeoff</i> Booking workspace</span>
        <h1>Plane Ticket Booking</h1>
        <p>Read the student briefing, configure the itinerary, then add passenger details and seats to complete the booking.</p>
      </div>
      <div class="ticket-head-chips">
        <span class="chip"><i class="material-icons">assignment</i> <?php echo htmlspecialchars($quiz['title'] ?? 'Practice Quiz'); ?></span>
        <?php if (!empty($quiz['code'])): ?>
          <span class="chip"><i class="material-icons">qr_code_2</i> <?php echo htmlspecialchars($quiz['code']); ?></span>
        <?php endif; ?>
        <span class="chip"><i class="material-icons">timer</i> <?php echo (int)($quiz['duration'] ?? 0); ?> min</span>
      </div>
    </div>

    <section class="prompt-card" aria-label="Student briefing">
      <div class="card prompt-panel">
        <div class="prompt-head">
          <div class="prompt-head-title">
            <span class="prompt-icon"><i class="material-icons">assignment</i></span>
            <div>
              <span class="section-kicker" style="margin-bottom:2px;">Student briefing</span>
              <h2>Your Task</h2>
            </div>
          </div>
          <span class="prompt-status"><i class="material-icons">bolt</i> Live prompt</span>
        </div>

        <?php if ($descObj): ?>
          <?php
            $pax = $descObj['passengers'] ?? ['adults' => 0, 'children' => 0, 'infants' => 0];
            $totalPax = ($pax['adults'] ?? 0) + ($pax['children'] ?? 0) + ($pax['infants'] ?? 0);
          ?>
          <div class="prompt-layout">
            <p class="prompt-description-text"><?php echo nl2br(htmlspecialchars($descObj['description'])); ?></p>

            <div class="prompt-meta-row">
              <span class="prompt-chip">
                <i class="material-icons">swap_horiz</i>
                <span class="prompt-chip-label">Flight type</span>
                <span class="prompt-chip-value"><?php echo htmlspecialchars($descObj['flight_type'] ?? ''); ?></span>
              </span>
              <span class="prompt-chip">
                <i class="material-icons">groups</i>
                <span class="prompt-chip-label">Passengers</span>
                <span class="prompt-chip-value">
                  <?php echo (int)$totalPax; ?> pax
                  (<?php echo (int)$pax['adults']; ?>A, <?php echo (int)$pax['children']; ?>C, <?php echo (int)$pax['infants']; ?>I)
                </span>
              </span>
              <span class="prompt-chip">
                <i class="material-icons">airline_seat_recline_extra</i>
                <span class="prompt-chip-label">Class</span>
                <span class="prompt-chip-value"><?php echo htmlspecialchars($descObj['class_of_service'] ?? ''); ?></span>
              </span>
              <?php if (!empty($descObj['assistances']) && is_array($descObj['assistances'])): ?>
                <?php foreach ($descObj['assistances'] as $a): ?>
                  <span class="prompt-chip">
                    <i class="material-icons">accessible</i>
                    <span class="prompt-chip-label">Assistance</span>
                    <span class="prompt-chip-value">P<?php echo (int)$a['passenger']; ?> &middot; <?php echo htmlspecialchars($a['type']); ?></span>
                  </span>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>

            <div class="prompt-sections">
              <?php if (!empty($descObj['segments']) && is_array($descObj['segments'])): ?>
                <div>
                  <div class="prompt-section-title">Flights</div>
                  <ul class="prompt-segment-list">
                    <?php foreach ($descObj['segments'] as $idx => $seg): ?>
                      <?php
                        $org  = strtoupper(trim($seg['origin'] ?? '---'));
                        $dst  = strtoupper(trim($seg['destination'] ?? '---'));
                        $date = trim($seg['date'] ?? '');
                      ?>
                      <li class="prompt-segment-item">
                        <span class="prompt-segment-bullet"></span>
                        <div class="prompt-segment-body">
                          <div class="prompt-segment-route">
                            Flight <?php echo $idx + 1; ?>: <?php echo htmlspecialchars($org); ?> &rarr; <?php echo htmlspecialchars($dst); ?>
                          </div>
                          <?php if ($date !== ''): ?>
                            <div class="prompt-segment-date">Date: <?php echo htmlspecialchars($date); ?></div>
                          <?php endif; ?>
                        </div>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                </div>
              <?php endif; ?>

              <div>
                <div class="prompt-section-title">What you need to do</div>
                <div class="prompt-instruction">
                  <?php echo htmlspecialchars($descObj['instruction'] ?? ''); ?>
                </div>
              </div>
            </div>
          </div>
        <?php else: ?>
          <div class="student-prompt-empty">
            No quiz prompt available. Open this page with
            <code>?id=&lt;quiz_id&gt;</code> to see the prompt.
          </div>
        <?php endif; ?>
      </div>
    </section>
  </div>

  <div class="container flight-config">
    <form id="flightForm" action="ticket.php" method="POST" name="form_submit" autocomplete="off" class="card flight-card">
      <div class="panel-head">
        <div>
          <span class="section-kicker">Step 1</span>
          <h2>Configure your flight</h2>
          <p>Select the journey type and enter the route details from the briefing.</p>
        </div>
        <span class="chip"><i class="material-icons" style="font-size:15px;color:var(--brand-2);">route</i> Itinerary</span>
      </div>

      <div class="flight-type-wrap">
        <span class="flight-type-label">Flight type</span>
        <div class="segmented" role="radiogroup" aria-label="Flight type">
          <label>
            <input name="flight_type" type="radio" value="ONE-WAY" <?php echo ($flight_type !== 'ROUND-TRIP') ? 'checked' : ''; ?> />
            One-way
          </label>
          <label>
            <input name="flight_type" type="radio" value="ROUND-TRIP" <?php echo ($flight_type === 'ROUND-TRIP') ? 'checked' : ''; ?> />
            Round-trip
          </label>
          <label>
            <input name="flight_type" type="radio" value="MULTI-CITY" <?php echo ($flight_type === 'MULTI-CITY') ? 'checked' : ''; ?> />
            Multi-city
          </label>
        </div>
      </div>

      <!-- SINGLE ROUTE (ONE-WAY / ROUND-TRIP) -->
      <div id="singleRouteWrap" class="route-grid">
        <div class="input-field">
          <label for="origin_autocomplete">Origin</label>
          <i class="material-icons prefix">flight_takeoff</i>
          <input type="text" id="origin_autocomplete" autocomplete="off"
            placeholder="<?php echo ($inputType === 'airport-code') ? 'e.g. MNL' : 'e.g. Manila'; ?>"
            value="<?php echo !empty($origin) ? htmlspecialchars(format_airport_display($origin, $iataMap)) : ''; ?>">
          <div class="error-text"><?php echo htmlspecialchars($errors['origin'] ?? ''); ?></div>
          <span class="field-hint"><?php echo ($inputType === 'airport-code') ? 'Enter the 3-letter IATA code.' : 'Enter the airport or city name.'; ?></span>
          <input type="hidden" id="origin" name="origin" value="<?php echo htmlspecialchars($origin); ?>">
        </div>

        <div class="input-field">
          <label for="destination_autocomplete">Destination</label>
          <i class="material-icons prefix">flight_land</i>
          <input type="text" id="destination_autocomplete" autocomplete="off"
            placeholder="<?php echo ($inputType === 'airport-code') ? 'e.g. CEB' : 'e.g. Cebu'; ?>"
            value="<?php echo !empty($destination) ? htmlspecialchars(format_airport_display($destination, $iataMap)) : ''; ?>">
          <div class="error-text"><?php echo htmlspecialchars($errors['destination'] ?? ''); ?></div>
          <span class="field-hint"><?php echo ($inputType === 'airport-code') ? 'Enter the 3-letter IATA code.' : 'Enter the airport or city name.'; ?></span>
          <input type="hidden" id="destination" name="destination" value="<?php echo htmlspecialchars($destination); ?>">
        </div>

        <div class="route-dates">
          <div class="input-field">
            <label for="flight-date">Departure</label>
            <i class="material-icons prefix">calendar_today</i>
            <input type="date" id="flight-date" name="flight_date" class="datepicker" value="<?php echo htmlspecialchars($flight_date); ?>" required>
            <div class="error-text"><?php echo htmlspecialchars($errors['flight_date'] ?? ''); ?></div>
          </div>
          <div class="input-field" id="return-date-wrapper" style="<?php echo ($flight_type === 'ROUND-TRIP') ? '' : 'display:none;'; ?>">
            <label for="return-date">Return</label>
            <i class="material-icons prefix">event</i>
            <input type="date" id="return-date" name="return_date" class="datepicker" value="<?php echo htmlspecialchars($return_date); ?>">
            <div class="error-text"><?php echo htmlspecialchars($errors['return_date'] ?? ''); ?></div>
          </div>
        </div>
      </div>

      <!-- MULTI-CITY: dynamic legs editor (hidden by default) -->
      <div id="multiLegsWrap" class="multi-city-panel" style="display:none;">
        <div class="multi-city-head">
          <div>
            <span class="section-kicker" style="margin-bottom:2px;">Itinerary builder</span>
            <strong>Multi-city flights</strong>
          </div>
          <button type="button" id="addLegBtn" class="btn-ghost">
            <i class="material-icons">add</i> Add flight
          </button>
        </div>
        <div id="legsList"></div>
        <p class="small-note">Add one row per flight segment in the order you will travel.</p>
      </div>
    </form>
  </div>

  <div class="container">
    <form id="bookingForm" method="POST" action="save_booking.php" class="card booking-card">
      <input type="hidden" name="quiz_id" value="<?php echo htmlspecialchars((string)$quizId); ?>">
      <input type="hidden" name="origin" id="booking_origin" value="">
      <input type="hidden" name="destination" id="booking_destination" value="">
      <input type="hidden" name="flight_date" id="booking_flight_date" value="">
      <input type="hidden" name="return_date" id="booking_return_date" value="">
      <input type="hidden" name="flight_type" id="booking_flight_type" value="">
      <input type="hidden" name="origin_airline" id="booking_origin_airline" value="">
      <input type="hidden" name="destination_airline" id="booking_destination_airline" value="">
      <input type="hidden" name="booking_legs" id="booking_legs" value="">

      <div class="panel-head">
        <div>
          <span class="section-kicker">Step 2</span>
          <h2>Passengers &amp; seats</h2>
          <p>Enter each traveller's details and choose their cabin class before picking a seat.</p>
        </div>
        <span class="chip"><i class="material-icons" style="font-size:15px;color:var(--brand-2);">groups</i> Up to 9 travellers</span>
      </div>

      <div id="ticketContainer">
        <div class="ticket-card">
          <button type="button" class="remove-btn" onclick="removeTicket(this)" title="Remove passenger" aria-label="Remove passenger" style="display:none;">
            <i class="material-icons">close</i>
          </button>

          <div class="ticket-card-head">
            <div class="counter">Passenger 1</div>
            <span class="ticket-tag"><i class="material-icons">confirmation_number</i> Traveller</span>
          </div>

          <div class="ticket-grid">
            <div class="input-field span-2">
              <label>Full Name</label>
              <i class="material-icons prefix">person</i>
              <input type="text" name="name[]" placeholder="As shown on passport" required autocomplete="off">
            </div>
            <div class="input-field">
              <label>Age</label>
              <i class="material-icons prefix">cake</i>
              <input type="number" name="age[]" min="0" max="130" placeholder="e.g. 24" required oninput="checkAge(this)">
            </div>
            <div class="input-field">
              <label>Passenger Type</label>
              <i class="material-icons prefix">badge</i>
              <input type="text" name="special[]" readonly placeholder="Auto from age">
            </div>
          </div>

          <div class="ticket-row-two">
            <div class="ticket-group">
              <span class="field-title">Gender</span>
              <div class="choice-row">
                <label class="custom-radio-inline">
                  <input type="radio" name="gender[0]" value="Male" required>
                  <span class="checkmark"></span> Male
                </label>
                <label class="custom-radio-inline">
                  <input type="radio" name="gender[0]" value="Female">
                  <span class="checkmark"></span> Female
                </label>
                <label class="custom-radio-inline">
                  <input type="radio" name="gender[0]" value="Prefer not to say">
                  <span class="checkmark"></span> Prefer not to say
                </label>
              </div>
            </div>

            <div class="pwd-group ticket-group">
              <span class="field-title">Special assistance</span>
              <div class="pwd-controls">
                <label class="custom-checkbox-inline">
                  <input type="checkbox" name="pwd[]" onchange="toggleImpairment(this)">
                  <span class="checkmark"></span>
                  <span>Request assistance</span>
                </label>
                <select name="impairment[]" class="impairment-field" disabled style="display:none;">
                  <option value="" disabled selected>Select assistance</option>
                  <option value="Wheelchair Assistance">Wheelchair Assistance</option>
                  <option value="Vision/Hearing Impairment">Vision/Hearing Impairment</option>
                  <option value="Reduced Mobility">Reduced Mobility</option>
                  <option value="Medical Assistance">Medical Assistance</option>
                  <option value="Other / Special Handling">Other / Special Handling</option>
                </select>
              </div>
            </div>
          </div>

          <div class="ticket-grid seat-grid">
            <div class="input-field">
              <label>Cabin / Seat Type</label>
              <i class="material-icons prefix">airline_seat_recline_normal</i>
              <div class="dropdown">
                <input type="text" name="seat[]" class="dropdown-trigger seat-input" data-target="dropdown_1" readonly required placeholder="Choose cabin class">
                <ul id="dropdown_1" class="dropdown-content seat-options hidden">
                  <li><a href="#" data-value="Economy">Economy</a></li>
                  <li><a href="#" data-value="Premium">Premium</a></li>
                  <li><a href="#" data-value="Business">Business</a></li>
                  <li><a href="#" data-value="First Class">First Class</a></li>
                </ul>
              </div>
            </div>
            <div class="input-field">
              <label>Seat Number</label>
              <i class="material-icons prefix">event_seat</i>
              <input type="text" name="seat_number[]" class="seat-number-input" placeholder="Pick a seat" autocomplete="off" required>
            </div>
          </div>
        </div>
      </div>

      <div class="passenger-toolbar">
        <button type="button" id="addTicketBtn" class="btn-ghost add-passenger-btn">
          <i class="material-icons">person_add</i> Add passenger
        </button>
        <span class="small-note">The cabin class you choose determines which seat map opens.</span>
      </div>

      <div class="form-actions">
        <button type="button" id="openSummary" class="btn-primary btn-large">
          <i class="material-icons">task_alt</i> Confirm Booking
        </button>
      </div>
    </form>
  </div>
</main>

<div id="summaryModal" class="modal hidden" role="dialog" aria-modal="true" aria-labelledby="summaryTitle">
  <div class="modal-content">
    <div class="modal-eyebrow">Review</div>
    <h4 id="summaryTitle">Booking Summary</h4>
    <div id="summaryContent"></div>
    <div id="summaryError" class="summary-error" style="display:none;"></div>
  </div>
  <div class="modal-footer">
    <button id="modalCancelBtn" type="button" class="btn-ghost">Cancel</button>
    <button id="modalConfirmBtn" type="button" class="btn-primary">Confirm Booking</button>
  </div>
</div>

<div id="seatPickerModal" class="modal modal-fixed-footer hidden" role="dialog" aria-modal="true" aria-labelledby="seatPickerTitle">
  <div class="modal-content">
    <div class="seat-modal-head">
      <div>
        <div class="modal-eyebrow">Cabin map</div>
        <h4 id="seatPickerTitle">Seat Picker</h4>
      </div>
      <span class="badge info"><i class="material-icons" style="font-size:14px;">airline_seat_recline_normal</i> Choose one seat</span>
    </div>
    <p class="seat-legend-note">
      First: rows 1&ndash;6 (1&ndash;2&ndash;1), Business: 7&ndash;20 (1&ndash;2&ndash;1), Premium: 25&ndash;27 (2&ndash;4&ndash;2), Economy: 30&ndash;40 (3&ndash;4&ndash;3)
    </p>

    <div class="seat-map-wrapper">
      <div id="cabinContainer"></div>
      <div id="seatMap" class="seat-map" aria-label="Seat map" role="application"></div>
    </div>

    <div class="legend">
      <span><span class="box selected"></span> Selected</span>
      <span><span class="box disabled"></span> Taken / Unavailable</span>
    </div>
    <div class="legend">
      <span><span class="box cabin-first"></span> First Class</span>
      <span><span class="box cabin-business"></span> Business Class</span>
      <span><span class="box cabin-premium"></span> Premium Economy</span>
      <span><span class="box cabin-economy"></span> Economy</span>
    </div>

    <div class="selection-summary">
      <h6>Selected seat</h6>
      <div id="selectedChips" class="chips"></div>
      <p id="summaryText" class="grey-text" style="margin:6px 0 0;font-size:0.82rem;"></p>
    </div>
  </div>

  <div class="modal-footer">
    <button type="button" id="clearSeatSelectionBtn" class="btn-ghost">Clear</button>
    <button type="button" class="btn modal-close" id="seatModalDoneBtn">Done</button>
  </div>
</div>

<script>const IATA_DATA = <?php echo json_encode($iataData, JSON_UNESCAPED_UNICODE); ?>;</script>

<script>
  // Ã°Å¸â€Â¹ Make the PHP-generated student prompt available in JS
  const QUIZ_PROMPT = <?php echo json_encode($descObj['description'] ?? null); ?>;
  const QUIZ_TYPE   = <?php echo json_encode($quiz['input_type'] ?? null); ?>;
  window.IATA_DATA = <?php echo json_encode($iataData); ?>;

  document.addEventListener('DOMContentLoaded', function () {
    // ====== SEAT PICKER (BOEING 777) CORE VARS ======
    let seatPickerModalInstance = null;
    let seatNumberTargetInput = null;       // which passenger input we're editing
    let summaryModal = null;                // vanilla shim for summaryModal.open()/close()

    // Vanilla shim for updateTextFields - toggles 'active' class on labels
    function updateTextFieldsInCard(card) {
      if (!card) return;
      const labels = card.querySelectorAll('.input-field label');
      labels.forEach(label => {
        const input = label.htmlFor ? document.querySelector('#' + label.htmlFor) : null;
        if (input && input.value) {
          label.classList.add('active');
        } else {
          label.classList.remove('active');
        }
      });
    }

    // Vanilla toast helper
    function showToast(msg) {
      const toast = document.createElement('div');
      toast.className = 'toast';
      toast.textContent = msg;
      toast.style.cssText = `
        position: fixed;
        bottom: 24px;
        left: 50%;
        transform: translateX(-50%);
        background: #dc3545;
        color: white;
        padding: 12px 24px;
        border-radius: 8px;
        z-index: 9999;
        font-size: 14px;
        box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        animation: slideIn 0.3s ease;
      `;
      document.body.appendChild(toast);
      // Auto-dismiss after 3 seconds
      setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transition = 'opacity 0.3s ease';
        setTimeout(() => toast.remove(), 300);
      }, 3000);
    }
    let activeCabinKeyForSelection = null;  // 'economy' | 'business' | 'premium' | 'first'
    let selectedSeats = new Set();          // single seat at a time
    let lastClickedSeat = null;
    let currentFilterKey = 'all';


    const CABINS = [
      {
        key: 'first',
        name: 'First Class',
        className: 'first',
        startRow: 1,
        endRow: 6,
        letters: ['A', '', 'D', 'G', '', 'K'] // 1Ã¢â‚¬â€œ2Ã¢â‚¬â€œ1
      },
      {
        key: 'business',
        name: 'Business Class',
        className: 'business',
        startRow: 7,
        endRow: 20,
        letters: ['A', '', 'D', 'G', '', 'K']
      },
      {
        key: 'premium',
        name: 'Premium Economy',
        className: 'premium',
        startRow: 25,
        endRow: 27,
        letters: ['A','B','','D','E','F','G','','J','K']
      },
      {
        key: 'economy',
        name: 'Economy',
        className: 'economy',
        startRow: 30,
        endRow: 40,
        letters: ['A','B','C','','D','E','F','G','','H','J','K']
      }
    ];
    
    function createCabinHeader(name, rowsText, className, key) {
      const wrap = document.createElement('div');
      wrap.className = 'cabin-header ' + className;
      wrap.setAttribute('data-cabin-key', key);
      const title = document.createElement('h6');
      title.textContent = name + ' (' + rowsText + ')';
      const line = document.createElement('div');
      line.className = 'line';
      wrap.appendChild(title);
      wrap.appendChild(line);
      return wrap;
    }

    function applyCabinFilter(filterKey) {
      currentFilterKey = filterKey || 'all';

      const rows = document.querySelectorAll('.seat-row');
      const headers = document.querySelectorAll('.cabin-header');

      rows.forEach(row => {
        const key = row.getAttribute('data-cabin-key');
        row.style.display = (key === filterKey) ? 'flex' : 'none';
      });

      headers.forEach(header => {
        const key = header.getAttribute('data-cabin-key');
        header.style.display = (key === filterKey) ? 'flex' : 'none';
      });
    }

    function clearSeatSelections() {
      document.querySelectorAll('.seat.selected').forEach(s => {
        s.classList.remove('selected');
        s.setAttribute('aria-pressed', 'false');
      });
      selectedSeats.clear();
      updateSeatSummary();
    }

    function updateSeatSummary() {
      const selectedChipsEl = document.getElementById('selectedChips');
      const summaryText = document.getElementById('summaryText');
      if (!selectedChipsEl || !summaryText) return;

      selectedChipsEl.innerHTML = '';

      const seats = Array.from(selectedSeats);
      if (seats.length) {
        const s = seats[0];
        const chip = document.createElement('div');
        chip.className = 'chip';
        chip.textContent = s;
        selectedChipsEl.appendChild(chip);
        summaryText.textContent = `Selected seat: ${s}`;
      } else {
        summaryText.textContent = 'No seat selected.';
      }
    }

    function getTakenSeatsExcludingCurrent() {
      const set = new Set();
      const inputs = document.querySelectorAll('input[name="seat_number[]"]');
      inputs.forEach(inp => {
        if (inp === seatNumberTargetInput) return;
        const v = (inp.value || '').trim().toUpperCase();
        if (v) set.add(v);
      });
      return set;
    }

    function markTakenSeatsDisabled() {
      const taken = getTakenSeatsExcludingCurrent();
      const allSeats = document.querySelectorAll('.seat');
      allSeats.forEach(seatEl => {
        const id = seatEl.getAttribute('data-seat');
        if (taken.has(id)) {
          seatEl.classList.add('disabled');
          seatEl.setAttribute('aria-disabled', 'true');
          seatEl.setAttribute('title', id + ' (taken)');
        } else {
          seatEl.classList.remove('disabled');
          seatEl.removeAttribute('aria-disabled');
        }
      });
    }

    function onSeatClick(ev, seatBtn) {
      if (seatBtn.classList.contains('disabled')) return;

      const seatCabinKey = seatBtn.getAttribute('data-cabin-key');

      // must be in the active cabin
      if (activeCabinKeyForSelection && seatCabinKey !== activeCabinKeyForSelection) {
        showToast('Please pick a seat in the selected class only.');
        return;
      }

      const seatId = seatBtn.getAttribute('data-seat');

      // single selection
      if (!seatBtn.classList.contains('selected') && selectedSeats.size >= 1) {
        document.querySelectorAll('.seat.selected').forEach(el => {
          el.classList.remove('selected');
          el.setAttribute('aria-pressed', 'false');
        });
        selectedSeats.clear();
      }

      const isSelected = seatBtn.classList.contains('selected');
      if (isSelected) {
        seatBtn.classList.remove('selected');
        seatBtn.setAttribute('aria-pressed', 'false');
        selectedSeats.delete(seatId);
      } else {
        seatBtn.classList.add('selected');
        seatBtn.setAttribute('aria-pressed', 'true');
        selectedSeats.add(seatId);
      }

      lastClickedSeat = seatId;
      updateSeatSummary();

      if (selectedSeats.size === 1 && seatNumberTargetInput) {
        const chosen = Array.from(selectedSeats)[0];
        seatNumberTargetInput.value = chosen;
        updateTextFieldsInCard(seatNumberTargetInput.closest('.ticket-card'));
        if (seatPickerModalInstance && seatPickerModalInstance.close) {
          seatPickerModalInstance.close();
        }
      }
    }

    function generateSeatLayout() {
      const seatMapEl = document.getElementById('seatMap');
      const cabinContainerEl = document.getElementById('cabinContainer');
      if (!seatMapEl || !cabinContainerEl) return;

      seatMapEl.innerHTML = '';
      cabinContainerEl.innerHTML = '';
      selectedSeats.clear();
      updateSeatSummary();

      CABINS.forEach(cabin => {
        const rowsText = cabin.startRow + ' to ' + cabin.endRow;
        const headerEl = createCabinHeader(cabin.name, rowsText, cabin.className, cabin.key);
        cabinContainerEl.appendChild(headerEl);

        for (let r = cabin.startRow; r <= cabin.endRow; r++) {
          const rowEl = document.createElement('div');
          rowEl.className = 'seat-row';
          rowEl.setAttribute('data-row', r);
          rowEl.setAttribute('data-cabin', cabin.name);
          rowEl.setAttribute('data-cabin-key', cabin.key);

          const rowLabel = document.createElement('div');
          rowLabel.className = 'row-label';
          rowLabel.textContent = r;
          rowEl.appendChild(rowLabel);

          cabin.letters.forEach(part => {
            if (part === '') {
              const aisle = document.createElement('div');
              aisle.className = 'aisle';
              rowEl.appendChild(aisle);
              return;
            }

            const seatId = `${r}${part}`;
            const seatBtn = document.createElement('button');
            seatBtn.type = 'button';
            seatBtn.className = 'seat ' + cabin.className;
            seatBtn.textContent = part;
            seatBtn.setAttribute('data-seat', seatId);
            seatBtn.setAttribute('data-cabin', cabin.name);
            seatBtn.setAttribute('data-cabin-key', cabin.key);
            seatBtn.setAttribute('aria-pressed', 'false');
            seatBtn.setAttribute('title', `${seatId} - ${cabin.name}`);
            seatBtn.setAttribute('aria-label', `Seat ${seatId} in ${cabin.name}`);

            seatBtn.addEventListener('click', (ev) => onSeatClick(ev, seatBtn));
            seatBtn.addEventListener('keydown', (ev) => {
              if (ev.key === 'Enter' || ev.key === ' ') {
                ev.preventDefault();
                seatBtn.click();
              }
            });

            rowEl.appendChild(seatBtn);
          });

          seatMapEl.appendChild(rowEl);
        }
      });

      applyCabinFilter('economy'); // default
    }
    
    // ===== General helpers =====
    /* ---------- MULTI-CITY: legs UI & helpers ---------- */
  function createLegRow(idx, legIndex, prefill) {
    // prefill: { origin_display, origin_iata, destination_display, destination_iata, date }
    const wrap = document.createElement('div');
    wrap.className = 'leg-row';
    wrap.dataset.legIndex = legIndex;

    wrap.innerHTML = `
      <div class="leg-field">
        <div class="input-field">
          <label for="leg_origin_display_${idx}_${legIndex}">Origin</label>
          <i class="material-icons prefix">flight_takeoff</i>
          <input type="text" class="leg-origin-display" id="leg_origin_display_${idx}_${legIndex}" placeholder="${QUIZ_TYPE === 'airport-code' ? 'Origin IATA (e.g. MNL)' : 'Origin airport / city'}" autocomplete="off">
          <input type="hidden" class="leg-origin-iata" id="leg_origin_iata_${idx}_${legIndex}" name="leg_origin_iata[]">
        </div>
      </div>
      <div class="leg-field">
        <div class="input-field">
          <label for="leg_dest_display_${idx}_${legIndex}">Destination</label>
          <i class="material-icons prefix">flight_land</i>
          <input type="text" class="leg-destination-display" id="leg_dest_display_${idx}_${legIndex}" placeholder="${QUIZ_TYPE === 'airport-code' ? 'Destination IATA (e.g. CEB)' : 'Destination airport / city'}" autocomplete="off">
          <input type="hidden" class="leg-destination-iata" id="leg_dest_iata_${idx}_${legIndex}" name="leg_destination_iata[]">
        </div>
      </div>
      <div class="leg-field leg-field-date">
        <div class="input-field">
          <label for="leg_date_${idx}_${legIndex}">Date</label>
          <i class="material-icons prefix">calendar_today</i>
          <input type="text" class="leg-date datepicker" id="leg_date_${idx}_${legIndex}" name="leg_date[]">
        </div>
      </div>
      <div class="leg-remove-wrap">
        <button type="button" class="remove-leg" title="Remove leg" aria-label="Remove leg"><i class="material-icons">delete_outline</i></button>
      </div>
    `;

    // prefill values if available
    if (prefill) {
      const od = wrap.querySelector('.leg-origin-display');
      const oi = wrap.querySelector('.leg-origin-iata');
      const dd = wrap.querySelector('.leg-destination-display');
      const di = wrap.querySelector('.leg-destination-iata');
      const ld = wrap.querySelector('.leg-date');

      if (od && prefill.origin_display) od.value = prefill.origin_display;
      if (oi && prefill.origin_iata) oi.value = prefill.origin_iata;
      if (dd && prefill.destination_display) dd.value = prefill.destination_display;
      if (di && prefill.destination_iata) di.value = prefill.destination_iata;
      if (ld && prefill.date) ld.value = prefill.date;
    }

    return wrap;
  }

  const legsListEl = document.getElementById('legsList');
  const singleRouteWrap = document.getElementById('singleRouteWrap');
  const multiLegsWrap = document.getElementById('multiLegsWrap');
  const addLegBtn = document.getElementById('addLegBtn');

  function clearAllLegs() {
    if (!legsListEl) return;
    legsListEl.innerHTML = '';
  }

  function addLeg(prefill = null) {
    if (!legsListEl) return;
    const idx = 0; // only one ticket context Ã¢â‚¬â€ keep idx 0 to match IDs
    const legIndex = legsListEl.querySelectorAll('.leg-row').length;
    const row = createLegRow(idx, legIndex, prefill);
    legsListEl.appendChild(row);

    // init datepicker for this row - vanilla JS replacement
    const dateInput = row.querySelector('.datepicker');
    if (dateInput) {
      dateInput.type = 'date';
      dateInput.min = new Date().toISOString().split('T')[0];
      // Set initial active state on label if value exists
      const lbl = document.querySelector('label[for="'+dateInput.id+'"]') || document.querySelector('.native-label[for="'+dateInput.id+'"]');
      if (lbl) {
        lbl.classList.toggle('active', !!dateInput.value);
      }
    }

    // attach autocomplete/behaviour for display <-> iata mapping
    const originDisplay = row.querySelector('.leg-origin-display');
    const originIata = row.querySelector('.leg-origin-iata');
    const destDisplay = row.querySelector('.leg-destination-display');
    const destIata = row.querySelector('.leg-destination-iata');

    if (QUIZ_TYPE === 'code-airport') {
      // users will type airport name (student answers with name) Ã¢â‚¬â€ store name in display and also attempt to lookup code
      if (originDisplay) initAirportNameDropdown(originDisplay.id, originIata.id);
      if (destDisplay) initAirportNameDropdown(destDisplay.id, destIata.id);
    } else {
      // users will input IATA code directly
      if (originDisplay) initPlainIataInput(originDisplay.id, originIata.id);
      if (destDisplay) initPlainIataInput(destDisplay.id, destIata.id);
    }

    // hide remove when only one leg remains
    function refreshLegRemoveButtons() {
      const rows = legsListEl.querySelectorAll('.leg-row');
      rows.forEach(r => {
        const b = r.querySelector('.remove-leg');
        if (b) b.style.display = (rows.length <= 1) ? 'none' : '';
      });
    }
    refreshLegRemoveButtons();

    const removeBtn = row.querySelector('.remove-leg');
    if (removeBtn) {
      removeBtn.addEventListener('click', function (e) {
        e.preventDefault();
        row.remove();
        refreshLegRemoveButtons();
      });
    }
  }

  if (addLegBtn) {
    addLegBtn.addEventListener('click', function (e) {
      e.preventDefault();
      addLeg();
    });
  }

  // Flight type radio toggles (show multi legs or single route)
  document.querySelectorAll('input[name="flight_type"]').forEach(radio => {
    radio.addEventListener('change', function () {
      if (this.value === 'MULTI-CITY') {
        // show legs editor
        if (singleRouteWrap) singleRouteWrap.style.display = 'none';
        if (multiLegsWrap) multiLegsWrap.style.display = '';
        // create at least one leg if none
        if (legsListEl && legsListEl.children.length === 0) addLeg();
      } else {
        // hide legs editor
        if (multiLegsWrap) multiLegsWrap.style.display = 'none';
        if (singleRouteWrap) singleRouteWrap.style.display = '';
      }

      // hide return-date for non RT
      if (this.value === 'ROUND-TRIP') {
        if (returnWrapper) returnWrapper.style.display = '';
      } else {
        if (returnWrapper) returnWrapper.style.display = 'none';
        if (returnInput) returnInput.value = '';
      }
    });
  });

  // When building booking hidden fields, include legs if present
  window.fillBookingHiddenFlightFields = function(flight) {
    // hidden fields
    const bOrigin = document.getElementById('booking_origin');
    const bDestination = document.getElementById('booking_destination');
    const bDate = document.getElementById('booking_flight_date');
    const bReturn = document.getElementById('booking_return_date');
    const bType = document.getElementById('booking_flight_type');
    const bOriginAir = document.getElementById('booking_origin_airline');
    const bDestAir = document.getElementById('booking_destination_airline');
    const bLegs = document.getElementById('booking_legs');

    // allow caller to pass a flight object; otherwise use DOM as source of truth
    flight = flight || {};

    // Detect multi-city legs in DOM and the selected flight type
    const legRows = document.querySelectorAll('.leg-row');
    const selectedType = (document.querySelector('input[name="flight_type"]:checked') || {}).value || 'ONE-WAY';

    if (legRows && legRows.length > 0 && selectedType === 'MULTI-CITY') {
      const legs = [];
      legRows.forEach(lr => {
        const oiEl = lr.querySelector('.leg-origin-iata');
        const diEl = lr.querySelector('.leg-destination-iata');
        const dateEl = lr.querySelector('.leg-date');
        const originIata = (oiEl && oiEl.value || '').toUpperCase();
        const destIata = (diEl && diEl.value || '').toUpperCase();
        const dateVal = dateEl && dateEl.value ? dateEl.value : '';
        legs.push({ origin: originIata, destination: destIata, date: dateVal });
      });

      const first = legs[0] || null;
      const last = legs[legs.length - 1] || null;

      if (bOrigin) bOrigin.value = first ? (first.origin || '') : '';
      if (bDestination) bDestination.value = last ? (last.destination || '') : '';
      if (bDate) bDate.value = first ? (first.date || '') : '';
      if (bReturn) bReturn.value = last ? (last.date || '') : '';
      if (bType) bType.value = 'MULTI-CITY';
      if (bOriginAir) bOriginAir.value = (window.IATA_LOOKUP && window.IATA_LOOKUP[bOrigin.value]) || '';
      if (bDestAir) bDestAir.value = (window.IATA_LOOKUP && window.IATA_LOOKUP[bDestination.value]) || '';
      if (bLegs) bLegs.value = JSON.stringify(legs); // <<< use standard JS stringify
      return;
    }

    // fallback = single-route behavior (ONE-WAY / ROUND-TRIP)
    const originCode = flight.origin || (document.getElementById('origin') && document.getElementById('origin').value) || '';
    const destCode   = flight.destination || (document.getElementById('destination') && document.getElementById('destination').value) || '';
    const depDate    = flight.flight_date || (document.getElementById('flight-date') && document.getElementById('flight-date').value) || '';
    const retDate    = flight.return_date || (document.getElementById('return-date') && document.getElementById('return-date').value) || '';
    const typeRadio  = document.querySelector('input[name="flight_type"]:checked');
    const typeVal    = flight.flight_type || (typeRadio ? typeRadio.value : 'ONE-WAY');

    if (bOrigin) bOrigin.value = originCode;
    if (bDestination) bDestination.value = destCode;
    if (bDate) bDate.value = depDate;
    if (bReturn) bReturn.value = retDate;
    if (bType) bType.value = typeVal;
    if (bOriginAir) bOriginAir.value = (window.IATA_LOOKUP && window.IATA_LOOKUP[originCode]) || '';
    if (bDestAir) bDestAir.value = (window.IATA_LOOKUP && window.IATA_LOOKUP[destCode]) || '';
    if (bLegs) bLegs.value = '';
  };

      function initIataDropdown(inputId) {
        const input = document.getElementById(inputId);
        if (!input || !window.IATA_DATA) return;
        const listId = inputId + '_iata_codes';
        let datalist = document.getElementById(listId);
        if (!datalist) {
          datalist = document.createElement('datalist');
          datalist.id = listId;
          window.IATA_DATA.forEach(function (it) {
            if (!it || !it.code) return;
            const opt = document.createElement('option');
            const bits = [it.code];
            if (it.city) bits.push(it.city);
            if (it.country) bits.push(it.country);
            if (it.name) bits.push(it.name);
            opt.value = it.code;
            opt.label = bits.join(' - ');
            datalist.appendChild(opt);
          });
          document.body.appendChild(datalist);
        }
        input.setAttribute('list', listId);
        input.addEventListener('input', function () {
          this.value = (this.value || '').toUpperCase().replace(/[^A-Z]/g, '').slice(0, 3);
        });
      }
      function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (m) {
          return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]);
        });
      }
      

      window.IATA_LOOKUP = {};
      IATA_DATA.forEach(it => window.IATA_LOOKUP[it.code] = it.name);

      // Use native date inputs (styled by css/app.css)
      const todayStr = new Date().toISOString().split('T')[0];
      document.querySelectorAll('.datepicker').forEach(function(elem) {
        if (elem.type !== 'date') elem.type = 'date';
        if (!elem.min) elem.min = todayStr;
      });

      // Dropdowns (event delegation also covers cloned passenger cards)
      document.addEventListener('click', function (e) {
        const trigger = e.target.closest('.dropdown-trigger');
        if (trigger) {
          e.preventDefault();
          const ddNow = trigger.getAttribute('data-target') ? document.getElementById(trigger.getAttribute('data-target')) : trigger.nextElementSibling;
          const isOpen = !ddNow || ddNow.classList.contains('hidden');
          document.querySelectorAll('.seat-options.dropdown-content').forEach(function (dd) {
            dd.classList.add('hidden');
            dd.classList.remove('block');
          });
          document.querySelectorAll('.dropdown-trigger').forEach(function (t) { t.classList.remove('open'); });
          if (isOpen && ddNow) {
            ddNow.classList.remove('hidden');
            ddNow.classList.add('block');
            trigger.classList.add('open');
          }
          return;
        }
        if (!e.target.closest('.dropdown')) {
          document.querySelectorAll('.seat-options.dropdown-content').forEach(function (dd) {
            dd.classList.add('hidden');
            dd.classList.remove('block');
          });
          document.querySelectorAll('.dropdown-trigger').forEach(function (t) { t.classList.remove('open'); });
        }
      });
      const modalElem = document.getElementById('summaryModal');
      // Vanilla JS Modal shim for summaryModal
      if (modalElem) {
        summaryModal = {
          open() {
            modalElem.classList.remove('hidden');
            modalElem.classList.add('block');
            modalElem.style.display = '';
            document.body.style.overflow = 'hidden';
          },
          close() {
            modalElem.classList.add('hidden');
            modalElem.classList.remove('block');
            modalElem.style.display = 'none';
            document.body.style.overflow = '';
          },
          isOpen() {
            return modalElem.style.display !== 'none' && !modalElem.classList.contains('hidden');
          }
        };
        // Overlay click to close
        modalElem.addEventListener('click', function(e) {
          if (e.target === modalElem || e.target.classList.contains('modal-close')) {
            summaryModal.close();
          }
        });
        // Escape key to close
        document.addEventListener('keydown', function(e) {
          if (e.key === 'Escape' && summaryModal.isOpen()) {
            summaryModal.close();
          }
        });
      }
      const openBtn = document.getElementById('openSummary');
      const confirmBtn = document.getElementById('modalConfirmBtn');
      const cancelBtn = document.getElementById('modalCancelBtn');
      const summaryContent = document.getElementById('summaryContent');
      const summaryError = document.getElementById('summaryError');
      const bookingForm = document.getElementById('bookingForm');
      const flightForm = document.getElementById('flightForm');

      // ===== init seat picker modal =====
      const seatPickerElem = document.getElementById('seatPickerModal');
      // Vanilla JS Modal shim for seat picker
      if (seatPickerElem) {
        seatPickerModalInstance = {
          open() {
            seatPickerElem.classList.remove('hidden');
            seatPickerElem.classList.add('block');
            seatPickerElem.style.display = '';
            document.body.style.overflow = 'hidden';
          },
          close() {
            seatPickerElem.classList.add('hidden');
            seatPickerElem.classList.remove('block');
            seatPickerElem.style.display = 'none';
            document.body.style.overflow = '';
          },
          isOpen() {
            return seatPickerElem.style.display !== 'none' && !seatPickerElem.classList.contains('hidden');
          }
        };
        // Overlay click to close
        seatPickerElem.addEventListener('click', function(e) {
          if (e.target === seatPickerElem || e.target.classList.contains('modal-close')) {
            seatPickerModalInstance.close();
          }
        });
        // Escape key to close
        document.addEventListener('keydown', function(e) {
          if (e.key === 'Escape' && seatPickerModalInstance.isOpen()) {
            seatPickerModalInstance.close();
          }
        });
        generateSeatLayout();
      }
      document.addEventListener('click', function (e) {
        if (e.target.classList && e.target.classList.contains('modal-overlay')) {
          if (seatPickerModalInstance && seatPickerModalInstance.close) {
            seatPickerModalInstance.close();
          }
        }
      });
      const clearSeatSelectionBtn = document.getElementById('clearSeatSelectionBtn');
      const seatModalDoneBtn = document.getElementById('seatModalDoneBtn');

      if (clearSeatSelectionBtn) {
        clearSeatSelectionBtn.addEventListener('click', function(e){
          e.preventDefault();
          clearSeatSelections();
        });
      }

      if (seatModalDoneBtn) {
        seatModalDoneBtn.addEventListener('click', function (e) {
          e.preventDefault();

          if (seatNumberTargetInput) {
            const chosen = Array.from(selectedSeats)[0] || '';
            if (chosen) {
              seatNumberTargetInput.value = chosen;
              updateTextFieldsInCard(seatNumberTargetInput.closest('.ticket-card'));
            }
          }

          if (seatPickerModalInstance && seatPickerModalInstance.close) {
            seatPickerModalInstance.close();
          }
        });
      }

      function initAirportNameInput(displayId, hiddenId) {
        const display = document.getElementById(displayId);
        const hidden  = document.getElementById(hiddenId);
        if (!display || !hidden) return;

        display.addEventListener('input', function () {
          hidden.value = (this.value || '').toUpperCase();
        });

        display.addEventListener('blur', function () {
          hidden.value = (this.value || '').toUpperCase();
        });

        if (display.value) {
          hidden.value = display.value.toUpperCase();
        }
      }
      // For quiz_type = 'code-airport': dropdown shows ONLY airport name/city, no code
      function initAirportNameDropdown(inputId, hiddenId) {
        const input  = document.getElementById(inputId);
        const hidden = document.getElementById(hiddenId);
        if (!input || !hidden || !window.IATA_DATA) return;

        // Build suggestions in the same label format used for grading:
        // AIRPORT NAME - CITY - COUNTRY (NO IATA CODE)
        const labels = [];
        const seen = new Set();
        window.IATA_DATA.forEach(it => {
          const parts = [];
          if (it.name)    parts.push(String(it.name).toUpperCase());
          if (it.city)    parts.push(String(it.city).toUpperCase());
          if (it.country) parts.push(String(it.country).toUpperCase());
          if (!parts.length) return;
          const label = parts.join(' - ');
          if (!seen.has(label)) { seen.add(label); labels.push(label); }
        });
        labels.sort();

        // Native datalist autocomplete (clean, keyboard-friendly)
        const listId = inputId + '_iata_list';
        let datalist = document.getElementById(listId);
        if (!datalist) {
          datalist = document.createElement('datalist');
          datalist.id = listId;
          labels.forEach(label => {
            const opt = document.createElement('option');
            opt.value = label;
            datalist.appendChild(opt);
          });
          document.body.appendChild(datalist);
        }
        input.setAttribute('list', listId);

        const sync = () => {
          hidden.value = (input.value || '').trim().toUpperCase();
        };
        input.addEventListener('input', sync);
        input.addEventListener('change', sync);
        input.addEventListener('blur', sync);
        if (input.value && !hidden.value) sync();
      }
      function initPlainIataInput(displayId, hiddenId) {
        const display = document.getElementById(displayId);
        const hidden  = document.getElementById(hiddenId);
        if (!display || !hidden) return;

        display.addEventListener('input', function () {
          let v = (this.value || '').toUpperCase().replace(/[^A-Z]/g, '').slice(0, 3);
          this.value = v;
          hidden.value = v;
        });

        display.addEventListener('blur', function () {
          hidden.value = (hidden.value || '').toUpperCase().replace(/[^A-Z]/g, '').slice(0,3);
        });

        if (display.value) {
          const m = display.value.match(/^([A-Za-z]{3})/);
          if (m) hidden.value = m[1].toUpperCase();
        }
      }

      if (QUIZ_TYPE === 'code-airport') {
        // Student answers AIRPORT NAME -> allow any text + name-only dropdown
        initAirportNameInput('origin_autocomplete', 'origin');
        initAirportNameInput('destination_autocomplete', 'destination');
        initAirportNameDropdown('origin_autocomplete', 'origin');
        initAirportNameDropdown('destination_autocomplete', 'destination');

        } else {
          // Default / airport-code: student answers IATA code -> 3 letters only
          initPlainIataInput('origin_autocomplete', 'origin');
          initPlainIataInput('destination_autocomplete', 'destination');
        }

      // Seat class option selection (delegated so cloned passenger cards work too)
      document.addEventListener('click', function (e) {
        const item = e.target.closest('.seat-options a');
        if (!item) return;
        e.preventDefault();
        const value = item.getAttribute('data-value');
        const dropdown = item.closest('.dropdown-content');
        const card = item.closest('.ticket-card');
        const trigger = card ? card.querySelector('.dropdown-trigger') : null;
        if (dropdown) {
          dropdown.classList.add('hidden');
          dropdown.classList.remove('block');
        }
        if (trigger) {
          trigger.value = value;
          trigger.classList.remove('open');
          if (card) updateTextFieldsInCard(card);
          const seatNumInput = card ? card.querySelector('.seat-number-input') : null;
          if (seatNumInput) seatNumInput.value = '';
        }
      });
      let ticketCount = 1;
      const maxTickets = 9;

      function attachSeatNumberPickerHandlers(root) {
        const cards = root ? [root] : Array.from(document.querySelectorAll('.ticket-card'));
        cards.forEach(card => {
          const seatNumberInput = card.querySelector('.seat-number-input');
          const seatTypeInput = card.querySelector('input[name="seat[]"]');

          if (!seatNumberInput) return;

          function openSeatPicker() {
            if (!seatPickerModalInstance) return;

            seatNumberTargetInput = seatNumberInput;

            // decide cabin from seat type
            let cabinKey = 'economy';
            const rawSeatType = (seatTypeInput && seatTypeInput.value || '').toLowerCase();
            if (rawSeatType.includes('first')) cabinKey = 'first';
            else if (rawSeatType.includes('business')) cabinKey = 'business';
            else if (rawSeatType.includes('premium')) cabinKey = 'premium';
            else cabinKey = 'economy';

            activeCabinKeyForSelection = cabinKey;
            applyCabinFilter(cabinKey);

            clearSeatSelections();
            markTakenSeatsDisabled();

            // preselect existing seat if valid for cabin
            const currentVal = (seatNumberInput.value || '').trim().toUpperCase();
            if (currentVal) {
              const seatEl = document.querySelector(`.seat[data-seat="${currentVal}"]`);
              if (seatEl && !seatEl.classList.contains('disabled')) {
                const seatCabinKey = seatEl.getAttribute('data-cabin-key');
                if (seatCabinKey === cabinKey) {
                  seatEl.classList.add('selected');
                  seatEl.setAttribute('aria-pressed','true');
                  selectedSeats.add(currentVal);
                  updateSeatSummary();
                }
              }
            }

            seatPickerModalInstance.open();
          }

          seatNumberInput.addEventListener('click', openSeatPicker);
          seatNumberInput.addEventListener('focus', openSeatPicker);
        });
      }

      // attach to initial card
      attachSeatNumberPickerHandlers();

      document.getElementById('addTicketBtn').addEventListener('click', () => {
        if (ticketCount >= maxTickets) {
          showToast('Maximum of 9 passengers per booking!');
          return;
        }
        const container = document.getElementById('ticketContainer');
        const firstTicket = container.querySelector('.ticket-card');
        const newTicket = firstTicket.cloneNode(true);
        ticketCount++;
        const newDropdownId = 'dropdown_' + ticketCount;

        const seatInput = newTicket.querySelector('input[name="seat[]"]');
        const dropdownContent = newTicket.querySelector('.dropdown-content');
        if (seatInput) seatInput.setAttribute('data-target', newDropdownId);
        if (dropdownContent) dropdownContent.setAttribute('id', newDropdownId);

        newTicket.querySelectorAll('input').forEach(input => {
          if (['checkbox', 'radio'].includes(input.type)) input.checked = false;
          else {
            input.value = '';
            if (input.name === 'special[]') input.readOnly = true;
          }
        });

        const index = ticketCount - 1;
        newTicket.querySelectorAll('input[type="radio"]').forEach(r => r.name = `gender[${index}]`);
        const impairmentField = newTicket.querySelector('.impairment-field');
          if (impairmentField) {
            impairmentField.name = `impairment[${index}]`;
            impairmentField.style.display = 'none';
            impairmentField.disabled = true;
            impairmentField.value = '';
            if (impairmentField.tagName === 'SELECT') {
              impairmentField.selectedIndex = 0;
            }
          }
        const pwdCheckbox = newTicket.querySelector('input[type="checkbox"]');
        if (pwdCheckbox) pwdCheckbox.name = `pwd[${index}]`;

        newTicket.querySelector('.counter').textContent = `Passenger ${ticketCount}`;
        const rem = newTicket.querySelector('.remove-btn');
        if (rem) rem.style.display = 'inline-flex';

        container.appendChild(newTicket);
        updateTextFieldsInCard(newTicket.querySelector('.ticket-card'));

        attachSeatNumberPickerHandlers(newTicket);

      });

      function removeTicket(btn) {
        const card = btn.closest('.ticket-card');
        if (!card || ticketCount <= 1) return;
        card.remove();
        ticketCount--;
        document.querySelectorAll('.ticket-card').forEach((card, index) => {
          const newIndex = index + 1;
          card.querySelector('.counter').textContent = `Passenger ${newIndex}`;
          const seatInput = card.querySelector('input[name="seat[]"]');
          const dropdownContent = card.querySelector('.dropdown-content');
          const newDropdownId = 'dropdown_' + newIndex;
          if (seatInput) seatInput.setAttribute('data-target', newDropdownId);
          if (dropdownContent) dropdownContent.setAttribute('id', newDropdownId);
          card.querySelectorAll('input[type="radio"]').forEach(r => r.name = `gender[${index}]`);
          const impairmentField = card.querySelector('.impairment-field');
          if (impairmentField) impairmentField.name = `impairment[${index}]`;
          const pwdCheckbox = card.querySelector('input[type="checkbox"]');
          if (pwdCheckbox) pwdCheckbox.name = `pwd[${index}]`;
          if (index === 0) {
            const rem = card.querySelector('.remove-btn');
            if (rem) rem.style.display = 'none';
          }
        });
      }
      window.removeTicket = removeTicket;

      function checkAge(input) {
        let age = parseInt(input.value);
        if (!isNaN(age) && age > 130) {
          age = 130;
          input.value = age;
        }
        const card = input.closest('.ticket-card');
        const typeField = card.querySelector('input[name="special[]"]');
        if (!isNaN(age)) {
          if (age <= 2) typeField.value = 'Infant';
          else if (age >= 3 && age <= 12) typeField.value = 'Child';
          else typeField.value = 'Adult';
        } else {
          typeField.value = '';
        }
      }
      window.checkAge = checkAge;

      function showToast(msg) {
  const toast = document.createElement('div');
  toast.className = 'toast';
  toast.textContent = msg;
  toast.style.cssText = `
    position: fixed;
    bottom: 24px;
    left: 50%;
    transform: translateX(-50%);
    background: #dc3545;
    color: white;
    padding: 12px 24px;
    border-radius: 8px;
    z-index: 9999;
    font-size: 14px;
    box-shadow: 0 4px 12px rgba(0,0,0,0.15);
    animation: slideIn 0.3s ease;
  `;
  document.body.appendChild(toast);
  // Auto-dismiss after 3 seconds
  setTimeout(() => {
    toast.style.opacity = '0';
    toast.style.transition = 'opacity 0.3s ease';
    setTimeout(() => toast.remove(), 300);
  }, 3000);
}

function updateTextFieldsInCard(card) {
  if (!card) return;
  const labels = card.querySelectorAll('.input-field label');
  labels.forEach(label => {
    const input = label.htmlFor ? document.querySelector('#' + label.htmlFor) : null;
    if (input && input.value) {
      label.classList.add('active');
    } else {
      label.classList.remove('active');
    }
  });
}

function toggleImpairment(checkbox) {
        const field = checkbox.closest('.pwd-group').querySelector('.impairment-field');
        if (!field) return;

        if (checkbox.checked) {
          field.style.display = 'inline-block';
          field.disabled = false;
        } else {
          field.style.display = 'none';
          field.disabled = true;

          // Reset value
          field.value = '';
          if (field.tagName === 'SELECT') {
            field.selectedIndex = 0; // back to "Select assistance"
          }
        }
      }
      window.toggleImpairment = toggleImpairment;

      const returnWrapper = document.getElementById('return-date-wrapper');
      const returnInput = document.getElementById('return-date');
      document.querySelectorAll('input[name="flight_type"]').forEach(radio => {
        radio.addEventListener('change', function () {
          if (this.value === 'ROUND-TRIP') {
            if (returnWrapper) returnWrapper.style.display = '';
          } else {
            if (returnWrapper) returnWrapper.style.display = 'none';
            if (returnInput) returnInput.value = '';
          }
        });
      });

      function showServerErrors(errors) {
        document.querySelectorAll('.error-text').forEach(el => el.textContent = '');
        if (!errors) return;
        if (errors.origin) {
          const originErr = document.querySelector('#origin_autocomplete').closest('.input-field').querySelector('.error-text');
          if (originErr) originErr.textContent = errors.origin;
        }
        if (errors.destination) {
          const destErr = document.querySelector('#destination_autocomplete').closest('.input-field').querySelector('.error-text');
          if (destErr) destErr.textContent = errors.destination;
        }
        if (errors.flight_date) {
          const dateErr = document.querySelector('#flight-date').closest('.input-field').querySelector('.error-text');
          if (dateErr) dateErr.textContent = errors.flight_date;
        }
        if (errors.return_date) {
          const retErrWrapper = document.querySelector('#return-date');
          if (retErrWrapper) {
            const retErr = retErrWrapper.closest('.input-field').querySelector('.error-text');
            if (retErr) retErr.textContent = errors.return_date;
          }
        }
        if (errors.login) showToast(errors.login);
        if (errors.db) showToast('Server error: ' + errors.db);
      }


      function buildSummaryAndOpen(flight) {
        fillBookingHiddenFlightFields(flight);

        const tickets = document.querySelectorAll('.ticket-card');
        const passengerCount = tickets.length;
        const typeLabel = (flight.flight_type === 'ROUND-TRIP') ? 'Round-trip'
                        : (flight.flight_type === 'MULTI-CITY') ? 'Multi-city'
                        : 'One-way';

        let html = '';

        if (QUIZ_PROMPT) {
          html += `<div class="summary-note"><i class="material-icons">assignment</i><div><strong>Student prompt</strong>${escapeHtml(QUIZ_PROMPT)}</div></div>`;
        }

        html += `<div class="summary-grid">
          <div class="summary-item"><span>Origin</span><strong>${escapeHtml(flight.origin || '—')}</strong></div>
          <div class="summary-item"><span>Destination</span><strong>${escapeHtml(flight.destination || '—')}</strong></div>
          <div class="summary-item"><span>Departure</span><strong>${escapeHtml(flight.flight_date || '—')}</strong></div>`;

        if (flight.flight_type === 'ROUND-TRIP') {
          html += `<div class="summary-item"><span>Return</span><strong>${escapeHtml(flight.return_date || '—')}</strong></div>`;
        }

        html += `<div class="summary-item"><span>Trip type</span><strong>${escapeHtml(typeLabel)}</strong></div>
          <div class="summary-item"><span>Passengers</span><strong>${passengerCount}</strong></div>
        </div>
        <div class="prompt-section-title">Passenger details</div>
        <div class="summary-passengers">`;

        tickets.forEach((card, idx) => {
          const name = (card.querySelector('input[name="name[]"]') || {}).value || '';
          const age = (card.querySelector('input[name="age[]"]') || {}).value || '';
          const type = (card.querySelector('input[name="special[]"]') || {}).value || '';
          const seat = (card.querySelector('input[name="seat[]"]') || {}).value || '';
          const seatNumber = (card.querySelector('input[name="seat_number[]"]') || {}).value || '';
          const genderRadio = card.querySelector('input[type="radio"]:checked');
          const gender = genderRadio ? genderRadio.value : 'Not set';
          const pwdCheckbox = card.querySelector('input[type="checkbox"]');
          const pwd = (pwdCheckbox && pwdCheckbox.checked) ? (card.querySelector('.impairment-field').value || 'PWD') : 'None';

          html += `<div class="summary-passenger">
            <h5>Passenger ${idx + 1}${type ? ' &middot; ' + escapeHtml(type) : ''}</h5>
            <div class="summary-passenger-grid">
              <div><b>Name</b><br>${escapeHtml(name || '—')}</div>
              <div><b>Age</b><br>${escapeHtml(age || '—')}</div>
              <div><b>Gender</b><br>${escapeHtml(gender)}</div>
              <div><b>Assistance</b><br>${escapeHtml(pwd)}</div>
              <div><b>Seat class</b><br>${escapeHtml(seat || '—')}</div>
              <div><b>Seat number</b><br>${escapeHtml(seatNumber || '—')}</div>
            </div>
          </div>`;
        });

        html += `</div>`;

        summaryContent.innerHTML = html;
        summaryModal.open();
      }
      openBtn.addEventListener('click', function (e) {
        e.preventDefault();
        showServerErrors(null);
        summaryError.style.display = 'none';

        fillBookingHiddenFlightFields();

        const fd = new FormData(flightForm || document.createElement('form'));
        fd.set('form_submit', '1');
        fd.set('ajax_validate', '1');
        fd.set('quiz_type', QUIZ_TYPE || '');
        // include numeric quiz_id if present in bookingForm hidden field (fallback)
        const qidField = document.querySelector('input[name="quiz_id"]');
        if (qidField && qidField.value) fd.set('quiz_id', qidField.value);

        // ensure we call ticket.php with the same querystring the page was loaded with
        const ajaxUrl = 'ticket.php' + (window.location.search || '');

        fetch(ajaxUrl, {
          method: 'POST',
          body: fd,
          credentials: 'same-origin'
        })
        .then(resp => resp.text())
        .then(text => {
          // try to parse JSON; if the server returned non-JSON, show helpful error
          let json = null;
          try {
            json = JSON.parse(text);
          } catch (err) {
            console.error('Validation response is not valid JSON:', text);
            showToast('Server returned unexpected response while validating. Check console.');
            summaryError.style.display = 'block';
            summaryError.textContent = 'Server validation error - see console for details.';
            return;
          }

          if (!json) {
            showToast('Invalid server response');
            return;
          }
          if (!json.ok) {
            showServerErrors(json.errors || {});
            showToast('Please fix the highlighted errors before continuing.');
            if (json.errors && Object.keys(json.errors).length) {
              summaryError.style.display = 'block';
              summaryError.textContent = 'Please fix the highlighted errors before continuing.';
              summaryError.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            return;
          }
          buildSummaryAndOpen(json.flight);
        })
        .catch(err => {
          console.error('Validation error', err);
          showToast('Network or server error while validating. Try again.');
        });
      });

      cancelBtn.addEventListener('click', function (e) {
        e.preventDefault();
        summaryModal.close();
      });

      confirmBtn.addEventListener('click', function (e) {
        e.preventDefault();
        const typeRadio = document.querySelector('input[name="flight_type"]:checked');
        const flight = {
          origin: document.getElementById('origin').value.trim(),
          destination: document.getElementById('destination').value.trim(),
          flight_date: document.getElementById('flight-date').value.trim(),
          return_date: document.getElementById('return-date') ? document.getElementById('return-date').value.trim() : '',
          flight_type: typeRadio ? typeRadio.value : 'ONE-WAY'
        };

        fillBookingHiddenFlightFields(flight);

        // disable confirm to prevent double-click and submit once
        confirmBtn.disabled = true;
        summaryModal.close();
        bookingForm.submit();
      });


    });

document.addEventListener('DOMContentLoaded', function () {
  const promptWrapper = document.querySelector('.prompt-card');
  if (!promptWrapper) return;

  let stickPoint = 0;
  let spacer = null;

  function recalc() {
    const rectTop = promptWrapper.getBoundingClientRect().top + window.scrollY;
    const height = promptWrapper.offsetHeight || 0;

    // stick when the MIDDLE of the prompt reaches the top of the screen
    stickPoint = rectTop + height / 2;

    if (!spacer) {
      spacer = document.createElement('div');
      promptWrapper.parentNode.insertBefore(spacer, promptWrapper);
    }
    spacer.style.height = height + 'px';
    spacer.style.display = promptWrapper.classList.contains('is-stuck') ? 'block' : 'none';
  }

  recalc();
  window.addEventListener('resize', recalc);

  function onScroll() {
    if (window.scrollY > stickPoint) {
      if (!promptWrapper.classList.contains('is-stuck')) {
        promptWrapper.classList.add('is-stuck');
        if (spacer) spacer.style.display = 'block';
      }
    } else {
      if (promptWrapper.classList.contains('is-stuck')) {
        promptWrapper.classList.remove('is-stuck');
        if (spacer) spacer.style.display = 'none';
      }
    }
  }

  window.addEventListener('scroll', onScroll);
});
</script>

<?php include('templates/footer.php'); ?>
