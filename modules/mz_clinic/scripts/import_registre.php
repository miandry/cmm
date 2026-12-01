<?php

/**
 * @file
 * Import du registre de consultations Vonjy Aina (Excel -> CSV) dans Drupal.
 *
 * Crée :
 *  - un patient (node "client") par personne : même nom + même adresse
 *    (insensible à la casse / aux accents) = même patient ;
 *  - une consultation (node "consultations", statut "completed") par ligne.
 *
 * Sans doublons : on peut relancer le script autant de fois que voulu.
 *  - une consultation est identifiée par son titre "REG-<N°>-<AAAAMMJJ>" :
 *    si elle existe déjà, la ligne est ignorée ;
 *  - un patient déjà présent (même nom + adresse, ou un patient créé dans
 *    l'application dont le titre commence par le N° du registre) est réutilisé
 *    et seuls ses champs vides sont complétés.
 *
 * Utilisation (depuis la racine Drupal, dans le conteneur web) :
 *   drush php:script modules/mz_clinic/scripts/import_registre.php -- FICHIER.csv [--dry-run] [--limit=N] [--uid=1]
 *
 * Le CSV s'obtient avec xlsx_to_csv.py (recommandé) ou via Excel
 * « Enregistrer sous > CSV » (colonnes A à P de la feuille Feuil1).
 */

use Drupal\node\Entity\Node;

require_once __DIR__ . '/registre_parser.php';

// ---------------------------------------------------------------------------
// Arguments.
$args = $extra ?? [];
$file = NULL;
$dry = FALSE;
$limit = 0;
$uid = 1;
foreach ($args as $a) {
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
if (!$file || !is_readable($file)) {
  echo "Usage : drush php:script modules/mz_clinic/scripts/import_registre.php -- FICHIER.csv [--dry-run] [--limit=N] [--uid=1]\n";
  return;
}

$db = \Drupal::database();
$etm = \Drupal::entityTypeManager();
$storage = $etm->getStorage('node');
$tz = new \DateTimeZone('Indian/Antananarivo');

// ---------------------------------------------------------------------------
// Index de l'existant.
echo "Lecture de l'existant...\n";

// Consultations déjà importées.
$existingCons = $db->query("SELECT title, nid FROM {node_field_data} WHERE type = 'consultations' AND title LIKE 'REG-%'")->fetchAllKeyed();

// Patients : clé nom|adresse -> nid ; N° de registre en tête de titre -> nid.
$patientByKey = [];
$patientByNum = [];
$q = $db->query("SELECT n.nid, n.title, a.field_adresse_value AS adresse
  FROM {node_field_data} n
  LEFT JOIN {node__field_adresse} a ON a.entity_id = n.nid
  WHERE n.type = 'client'");
foreach ($q as $row) {
  $patientByKey[registre_norm($row->title) . '|' . registre_norm((string) $row->adresse)] = (int) $row->nid;
  if (preg_match('/^(\d{3,6})\b/', trim($row->title), $m)) {
    $patientByNum[$m[1]] = $patientByNum[$m[1]] ?? (int) $row->nid;
  }
}
echo count($existingCons) . " consultations déjà importées, " . count($patientByKey) . " patients existants.\n";

// ---------------------------------------------------------------------------
// Import.
$stats = [
  'lignes' => 0, 'ignorees_vides' => 0, 'deja_importees' => 0,
  'consultations' => 0, 'patients_crees' => 0, 'patients_existants_reutilises' => 0,
  'dates_deduites' => 0,
];
// Dernière consultation (date + nid) par patient, pour field_consultation.
$lastConsByPatient = [];
// Infos les plus récentes par patient à compléter à la fin.
$patientInfo = [];
$seenKeys = [];
$reused = [];
$prevDate = NULL;
$prevAdresse = '';
$batch = 0;
$tx = NULL;

$flush = function () use (&$tx, $storage) {
  $tx = NULL;
  $storage->resetCache();
  drupal_static_reset();
};

foreach (registre_read_csv($file) as $r) {
  $stats['lignes']++;

  // Adresse "MM ADRESSE" = adresse de la ligne précédente.
  if (registre_is_same_address($r['adresse'])) {
    $r['adresse'] = $prevAdresse;
  }
  if ($r['adresse'] !== '') {
    $prevAdresse = $r['adresse'];
  }

  $date = registre_parse_date($r['date']);
  if (!$date) {
    $date = $prevDate;
    $stats['dates_deduites']++;
  }
  $prevDate = $date ?: $prevDate;

  if (!registre_is_consultation($r) || !$date) {
    $stats['ignorees_vides']++;
    continue;
  }

  $key = registre_consultation_key($r, $date);
  if (isset($seenKeys[$key])) {
    $key .= '-L' . $r['_line'];
  }
  $seenKeys[$key] = TRUE;
  if (isset($existingCons[$key])) {
    $stats['deja_importees']++;
    continue;
  }

  if ($limit && $stats['consultations'] >= $limit) {
    break;
  }

  $ts = (new \DateTimeImmutable($date . ' 08:00:00', $tz))->getTimestamp();
  $nom = $r['nom'] !== '' ? $r['nom'] : 'Patient N° ' . ($r['num'] !== '' ? $r['num'] : 'L' . $r['_line']);
  $pkey = registre_norm($nom) . '|' . registre_norm($r['adresse']);
  $num = preg_replace('/\D+/', '', $r['num']);
  $age = registre_age($r['age'], $r['mois']);
  $sexe = registre_sexe($r['sexe']);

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

  // Infos patient (les plus récentes l'emportent ; le fichier est chronologique).
  $info = &$patientInfo[$pnid];
  foreach (['field_adresse' => $r['adresse'], 'field_phone' => $r['contact']] as $f => $v) {
    if ($v !== '') {
      $info[$f] = mb_substr($v, 0, 255);
    }
  }
  if ($age !== NULL) {
    $info['field_age'] = $age;
  }
  if ($sexe) {
    $info['field_sexe'] = $sexe;
  }
  unset($info);

  // --- Consultation.
  $p = registre_parametres($r['parametre']);
  $values = [
    'type' => 'consultations',
    'title' => $key,
    'uid' => $uid,
    'status' => 1,
    'created' => $ts,
    'changed' => $ts,
    'field_client' => $pnid,
    'field_consultation_status' => 'completed',
    'field_motif' => $r['pathologie'],
    'field_instructions' => $r['traitement'],
    'field_conseils' => registre_notes($r),
  ];
  if ($p['temperature'] !== NULL) {
    $values['field_temperature'] = $p['temperature'];
  }
  if ($p['tension'] !== NULL) {
    $values['field_tension_arterielle'] = $p['tension'];
  }
  if ($p['poids'] !== NULL) {
    $values['field_poids'] = $p['poids'];
  }

  if (!$dry) {
    $cons = Node::create($values);
    $cons->save();
    $cnid = (int) $cons->id();
    $existingCons[$key] = $cnid;
    if (!isset($lastConsByPatient[$pnid]) || $lastConsByPatient[$pnid][0] <= $ts) {
      $lastConsByPatient[$pnid] = [$ts, $cnid];
    }
  }
  $stats['consultations']++;

  if (++$batch % 250 === 0) {
    if (!$dry) {
      $flush();
    }
    echo "  ... {$stats['consultations']} consultations (ligne {$r['_line']})\n";
  }
}
if (!$dry) {
  $flush();
}

// ---------------------------------------------------------------------------
// Compléter les patients : champs vides seulement pour les patients existants,
// tout pour les patients créés ; + lien vers la dernière consultation.
if (!$dry) {
  echo "Mise à jour des fiches patients...\n";
  $i = 0;
  foreach ($patientInfo as $pnid => $info) {
    $isNew = !empty($info['_new']);
    unset($info['_new']);
    $patient = $storage->load($pnid);
    if (!$patient) {
      continue;
    }
    $changed = FALSE;
    if ($i % 250 === 0) {
      $tx = $db->startTransaction();
    }
    foreach ($info as $f => $v) {
      if ($patient->hasField($f) && ($isNew || $patient->get($f)->isEmpty())) {
        $patient->set($f, $v);
        $changed = TRUE;
      }
    }
    if (isset($lastConsByPatient[$pnid]) && $patient->hasField('field_consultation')
      && ($isNew || $patient->get('field_consultation')->isEmpty())) {
      $patient->set('field_consultation', $lastConsByPatient[$pnid][1]);
      if ($patient->hasField('field_last_consultation_status')) {
        $patient->set('field_last_consultation_status', 1);
      }
      $changed = TRUE;
    }
    if ($changed) {
      $patient->save();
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
  echo str_pad($k, 22) . ": $v\n";
}
