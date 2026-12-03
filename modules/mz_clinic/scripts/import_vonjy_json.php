<?php

/**
 * @file
 * Insère les patients et consultations du registre Vonjy Aina à partir de
 * vonjy_aina.json (section "registre_consultations.lignes").
 *
 * Correspondance :
 *  - Patient (node "client") : nom, age_ans, sexe, adresse, contact.
 *    Même nom + même adresse (sans casse / accents) = même patient.
 *  - Consultation (node "consultations", statut "completed") :
 *      Motif de consultation (field_motif)                 = pathologie
 *      Instructions pharmaceutiques (field_instructions)   = traitement + dr
 *      Température / Tension / Poids                       = temperature / tension / poids_kg
 *      Conseils (field_conseils)                           = paramètre brut, observation, AG, DPA
 *    Date de création = date de la ligne.
 *
 * Sans doublons, relançable : une consultation a pour titre
 * "REG-<numero>-<AAAAMMJJ>" ; si ce titre existe déjà, la ligne est ignorée.
 * Un patient existant (même nom + adresse, ou patient créé dans l'appli dont
 * le titre commence par le numéro du registre) est réutilisé et seuls ses
 * champs vides sont complétés.
 *
 * Utilisation (racine Drupal, dans le conteneur web) :
 *   drush php:script modules/mz_clinic/scripts/import_vonjy_json.php -- [FICHIER.json|URL] [--dry-run] [--limit=N] [--uid=1]
 *   Sans fichier : télécharge https://centre-medical-vonjyaina.site/sites/default/files/2026-12/vonjy_aina.json
 */

use Drupal\node\Entity\Node;

// ---------------------------------------------------------------------------
// Arguments.
$file = NULL;
$dry = FALSE;
$limit = 0;
$uid = 1;
foreach (($extra ?? []) as $a) {
  if ($a === '--dry-run') {
    $dry = TRUE;
  }
  elseif (preg_match('/^--limit=(\d+)$/', $a, $m)) {
    $limit = (int) $m[1];
  }
  elseif (preg_match('/^--uid=(\d+)$/', $a, $m)) {
    $uid = (int) $m[1];
  }
  elseif ($a !== '--') {
    $file = $a;
  }
}
// Source par défaut : le fichier déposé sur le site.
$file = $file ?: 'https://centre-medical-vonjyaina.site/sites/default/files/2026-12/vonjy_aina.json';

ini_set('memory_limit', '-1');
if (preg_match('#^https?://#', $file)) {
  echo "Téléchargement de $file ...\n";
  try {
    $raw = (string) \Drupal::httpClient()->get($file, ['timeout' => 300])->getBody();
  }
  catch (\Throwable $e) {
    echo "Téléchargement impossible : " . $e->getMessage() . "\n";
    return;
  }
}
elseif (is_readable($file)) {
  $raw = file_get_contents($file);
}
else {
  echo "Usage : drush php:script modules/mz_clinic/scripts/import_vonjy_json.php -- [FICHIER.json|URL] [--dry-run] [--limit=N] [--uid=1]\n";
  return;
}
$data = json_decode($raw, TRUE);
unset($raw);
$lignes = $data['registre_consultations']['lignes'] ?? (is_array($data) && isset($data[0]) ? $data : NULL);
if (!is_array($lignes)) {
  echo "JSON invalide : section registre_consultations.lignes introuvable.\n";
  return;
}

/**
 * Normalise un nom / une adresse pour la comparaison.
 */
$norm = function (?string $s): string {
  $s = mb_strtoupper(trim((string) $s));
  if (function_exists('transliterator_transliterate')) {
    $s = transliterator_transliterate('Any-Latin; Latin-ASCII', $s);
  }
  $s = preg_replace('/[^A-Z0-9]+/', ' ', $s);
  return trim(preg_replace('/\s+/', ' ', $s));
};
$txt = fn($v) => trim((string) ($v ?? ''));

$db = \Drupal::database();
$storage = \Drupal::entityTypeManager()->getStorage('node');
$tz = new \DateTimeZone('Indian/Antananarivo');

// ---------------------------------------------------------------------------
// Index de l'existant.
echo count($lignes) . " lignes dans le JSON. Lecture de l'existant...\n";
$existingCons = $db->query("SELECT title, nid FROM {node_field_data} WHERE type = 'consultations' AND title LIKE 'REG-%'")->fetchAllKeyed();
$patientByKey = [];
$patientByNum = [];
$q = $db->query("SELECT n.nid, n.title, a.field_adresse_value AS adresse
  FROM {node_field_data} n
  LEFT JOIN {node__field_adresse} a ON a.entity_id = n.nid
  WHERE n.type = 'client'");
foreach ($q as $row) {
  $patientByKey[$norm($row->title) . '|' . $norm($row->adresse)] = (int) $row->nid;
  if (preg_match('/^(\d{3,6})\b/', trim($row->title), $m)) {
    $patientByNum[$m[1]] = $patientByNum[$m[1]] ?? (int) $row->nid;
  }
}
echo count($existingCons) . " consultations REG- déjà présentes, " . count($patientByKey) . " patients existants.\n";

// ---------------------------------------------------------------------------
// Import.
$stats = [
  'lignes' => 0, 'ignorees_non_consultation' => 0, 'deja_importees' => 0,
  'consultations_creees' => 0, 'patients_crees' => 0, 'patients_existants_reutilises' => 0,
];
$patientInfo = [];
$lastCons = [];
$seenKeys = [];
$reused = [];
$tx = NULL;
$n = 0;
$flush = function () use (&$tx, $storage) {
  $tx = NULL;
  $storage->resetCache();
  drupal_static_reset();
};

foreach ($lignes as $r) {
  $stats['lignes']++;
  $date = $txt($r['date'] ?? '');
  if (empty($r['est_consultation']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $stats['ignorees_non_consultation']++;
    continue;
  }

  $num = isset($r['numero']) && $r['numero'] !== NULL ? (string) $r['numero'] : '';
  $line = (string) ($r['ligne_excel'] ?? $stats['lignes']);
  $key = ($num !== '' ? 'REG-' . $num : 'REG-L' . $line) . '-' . str_replace('-', '', $date);
  if (isset($seenKeys[$key])) {
    $key .= '-L' . $line;
  }
  $seenKeys[$key] = TRUE;
  if (isset($existingCons[$key])) {
    $stats['deja_importees']++;
    continue;
  }
  if ($limit && $stats['consultations_creees'] >= $limit) {
    break;
  }

  $ts = (new \DateTimeImmutable($date . ' 08:00:00', $tz))->getTimestamp();
  $nom = $txt($r['nom']) !== '' ? $txt($r['nom']) : 'Patient N° ' . ($num !== '' ? $num : 'L' . $line);
  $adresse = $txt($r['adresse']);
  $pkey = $norm($nom) . '|' . $norm($adresse);

  if ($tx === NULL && !$dry) {
    $tx = $db->startTransaction();
  }

  // --- Patient.
  $pnid = $patientByKey[$pkey] ?? ($num !== '' ? ($patientByNum[$num] ?? NULL) : NULL);
  if ($pnid) {
    if (empty($patientInfo[$pnid]['_new']) && !isset($reused[$pnid])) {
      $reused[$pnid] = TRUE;
      $stats['patients_existants_reutilises']++;
    }
  }
  else {
    if ($dry) {
      $pnid = -1 - $stats['patients_crees'];
    }
    else {
      $patient = Node::create([
        'type' => 'client',
        'title' => mb_substr($nom, 0, 255),
        'uid' => $uid,
        'status' => 1,
        'created' => $ts,
        'changed' => $ts,
      ]);
      $patient->save();
      $pnid = (int) $patient->id();
    }
    $patientInfo[$pnid]['_new'] = TRUE;
    $stats['patients_crees']++;
  }
  $patientByKey[$pkey] = $pnid;
  if ($num !== '') {
    $patientByNum[$num] = $patientByNum[$num] ?? $pnid;
  }
  // Valeurs les plus récentes (le registre est chronologique).
  if ($adresse !== '') {
    $patientInfo[$pnid]['field_adresse'] = mb_substr($adresse, 0, 255);
  }
  if ($txt($r['contact']) !== '') {
    $patientInfo[$pnid]['field_phone'] = mb_substr($txt($r['contact']), 0, 255);
  }
  if (isset($r['age_ans']) && $r['age_ans'] !== NULL) {
    $patientInfo[$pnid]['field_age'] = (int) $r['age_ans'];
  }
  if (in_array($r['sexe'] ?? NULL, ['masculin', 'feminin'], TRUE)) {
    $patientInfo[$pnid]['field_sexe'] = $r['sexe'];
  }

  // --- Consultation.
  $instructions = implode("\n", array_filter([$txt($r['traitement']), $txt($r['dr'])], 'strlen'));
  $notes = [];
  if ($txt($r['parametre']) !== '') {
    $notes[] = 'Paramètres : ' . $txt($r['parametre']);
  }
  if ($txt($r['observation']) !== '') {
    $notes[] = 'Observation : ' . $txt($r['observation']);
  }
  foreach (['ag' => 'AG', 'dpa' => 'DPA'] as $k => $label) {
    if ($txt($r[$k] ?? '') !== '') {
      $notes[] = $label . ' : ' . preg_replace('/^(\d{4})-(\d{2})-(\d{2}) 00:00:00$/', '$3/$2/$1', $txt($r[$k]));
    }
  }
  $notes[] = 'Importé du registre Excel (N° ' . ($num !== '' ? $num : '-') . ', ligne ' . $line . ')';

  $values = [
    'type' => 'consultations',
    'title' => $key,
    'uid' => $uid,
    'status' => 1,
    'created' => $ts,
    'changed' => $ts,
    'field_client' => $pnid,
    'field_consultation_status' => 'completed',
    'field_motif' => $txt($r['pathologie']),
    'field_instructions' => $instructions,
    'field_conseils' => implode("\n", $notes),
  ];
  if (isset($r['temperature']) && $r['temperature'] !== NULL) {
    $values['field_temperature'] = (float) $r['temperature'];
  }
  if ($txt($r['tension'] ?? '') !== '') {
    $values['field_tension_arterielle'] = $txt($r['tension']);
  }
  if (isset($r['poids_kg']) && $r['poids_kg'] !== NULL) {
    $values['field_poids'] = (float) $r['poids_kg'];
  }

  if (!$dry) {
    $cons = Node::create($values);
    $cons->save();
    $cnid = (int) $cons->id();
    $existingCons[$key] = $cnid;
    if (!isset($lastCons[$pnid]) || $lastCons[$pnid][0] <= $ts) {
      $lastCons[$pnid] = [$ts, $cnid];
    }
  }
  $stats['consultations_creees']++;

  if (++$n % 250 === 0) {
    if (!$dry) {
      $flush();
    }
    echo "  ... {$stats['consultations_creees']} consultations (ligne Excel $line)\n";
  }
}
if (!$dry) {
  $flush();
}

// ---------------------------------------------------------------------------
// Fiches patients : tout pour les nouveaux, champs vides seulement pour les
// existants ; lien vers la dernière consultation.
if (!$dry) {
  echo "Mise à jour des fiches patients...\n";
  $i = 0;
  foreach ($patientInfo as $pnid => $info) {
    $isNew = !empty($info['_new']);
    unset($info['_new']);
    if ($i % 250 === 0) {
      $tx = $db->startTransaction();
    }
    $patient = $storage->load($pnid);
    if ($patient) {
      $changed = FALSE;
      foreach ($info as $f => $v) {
        if ($patient->hasField($f) && ($isNew || $patient->get($f)->isEmpty())) {
          $patient->set($f, $v);
          $changed = TRUE;
        }
      }
      if (isset($lastCons[$pnid]) && $patient->hasField('field_consultation')
        && ($isNew || $patient->get('field_consultation')->isEmpty())) {
        $patient->set('field_consultation', $lastCons[$pnid][1]);
        if ($patient->hasField('field_last_consultation_status')) {
          $patient->set('field_last_consultation_status', 1);
        }
        $changed = TRUE;
      }
      if ($changed) {
        $patient->save();
      }
    }
    if (++$i % 250 === 0) {
      $flush();
      echo "  ... $i patients\n";
    }
  }
  $flush();
}

echo "\n" . ($dry ? "[SIMULATION — rien n'a été enregistré]\n" : "Import terminé.\n");
foreach ($stats as $k => $v) {
  echo str_pad($k, 30) . ": $v\n";
}
