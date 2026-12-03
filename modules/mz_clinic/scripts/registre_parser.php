<?php

/**
 * @file
 * Fonctions pures de lecture / normalisation du registre de consultations
 * Vonjy Aina (export CSV du fichier Excel). Aucune dépendance Drupal, pour
 * pouvoir être testées seules.
 */

const REGISTRE_COLS = [
  'num', 'date', 'civilite', 'nom', 'age', 'mois', 'sexe', 'adresse',
  'contact', 'parametre', 'pathologie', 'traitement', 'observation',
  'dr', 'ag', 'dpa',
];

/**
 * Lit le CSV et renvoie un générateur de lignes associatives.
 *
 * Accepte le CSV produit par xlsx_to_csv.py (virgule, UTF-8) ou un CSV
 * enregistré depuis Excel (point-virgule, éventuellement Windows-1252).
 */
function registre_read_csv(string $path): \Generator {
  $fh = fopen($path, 'r');
  if (!$fh) {
    throw new \RuntimeException("Impossible d'ouvrir $path");
  }
  $first = fgets($fh);
  $delim = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
  rewind($fh);
  $header = fgetcsv($fh, 0, $delim, '"', '');
  $line = 1;
  while (($row = fgetcsv($fh, 0, $delim, '"', '')) !== FALSE) {
    $line++;
    $out = ['_line' => $line];
    foreach (REGISTRE_COLS as $i => $key) {
      $v = (string) ($row[$i] ?? '');
      if ($v !== '' && !mb_check_encoding($v, 'UTF-8')) {
        $v = mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
      }
      $out[$key] = trim(preg_replace('/\s+/u', ' ', $v));
    }
    yield $out;
  }
  fclose($fh);
}

/**
 * Date du registre -> 'Y-m-d' ou NULL.
 *
 * Formats vus : "2021-01-01 00:00:00", "jeudi 13 mai 2021", "28- dec-2025",
 * "1- sept- 2026", "13/05/2021", numéro de série Excel.
 */
function registre_parse_date(string $s): ?string {
  $s = trim($s);
  if ($s === '') {
    return NULL;
  }
  if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) {
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "$m[1]-$m[2]-$m[3]" : NULL;
  }
  if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{2,4})$#', $s, $m)) {
    $y = (int) $m[3] < 100 ? 2000 + (int) $m[3] : (int) $m[3];
    return checkdate((int) $m[2], (int) $m[1], $y) ? sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]) : NULL;
  }
  if (preg_match('/^\d{5}(\.\d+)?$/', $s)) {
    // Numéro de série Excel (jours depuis 1899-12-30).
    return gmdate('Y-m-d', ((int) $s - 25569) * 86400);
  }
  $months = [
    'jan' => 1, 'fev' => 2, 'fév' => 2, 'mar' => 3, 'avr' => 4, 'mai' => 5,
    'juin' => 6, 'juil' => 7, 'aou' => 8, 'aoû' => 8, 'sep' => 9, 'oct' => 10,
    'nov' => 11, 'dec' => 12, 'déc' => 12,
  ];
  $l = mb_strtolower($s);
  if (preg_match('/(\d{1,2})\s*-?\s*([a-zéû]+)\.?\s*-?\s*(\d{4})/u', $l, $m)) {
    $word = $m[2];
    foreach ($months as $prefix => $num) {
      if (str_starts_with($word, $prefix)) {
        // "juin"/"juil" avant "ju..." : ordre du tableau suffisant.
        if (checkdate($num, (int) $m[1], (int) $m[3])) {
          return sprintf('%04d-%02d-%02d', $m[3], $num, $m[1]);
        }
      }
    }
  }
  return NULL;
}

/**
 * Normalise un texte pour comparer des noms / adresses.
 */
function registre_norm(string $s): string {
  $s = mb_strtoupper(trim($s));
  if (function_exists('transliterator_transliterate')) {
    $s = transliterator_transliterate('Any-Latin; Latin-ASCII', $s);
  }
  else {
    $s = strtr($s, ['É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'À' => 'A', 'Â' => 'A', 'Î' => 'I', 'Ï' => 'I', 'Ô' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ç' => 'C', 'Œ' => 'OE']);
  }
  $s = preg_replace('/[^A-Z0-9]+/', ' ', $s);
  return trim(preg_replace('/\s+/', ' ', $s));
}

/**
 * "MM ADRESSE", "idem"... signifie : même adresse que la ligne précédente.
 */
function registre_is_same_address(string $s): bool {
  $n = registre_norm($s);
  return in_array($n, ['MM ADRESSE', 'MM ADRESS', 'MEME ADRESSE', 'M ADRESSE', 'IDEM', 'ID', 'MM', 'MM ADR'], TRUE);
}

/**
 * Sexe -> valeur de field_sexe ('masculin' / 'feminin') ou NULL.
 */
function registre_sexe(string $s): ?string {
  $n = registre_norm($s);
  if ($n === 'F') {
    return 'feminin';
  }
  if ($n === 'M' || $n === 'G') {
    return 'masculin';
  }
  return NULL;
}

/**
 * Âge en années (entier) ; un âge en mois / jours seul donne 0.
 */
function registre_age(string $age, string $mois): ?int {
  if (preg_match('/^(\d{1,3})(?:[.,]\d+)?\s*(ANS?)?$/i', trim($age), $m) && (int) $m[1] <= 120) {
    return (int) $m[1];
  }
  if (preg_match('/(\d+)\s*(MOIS|M|J|JOURS?|SEM)/i', $age . ' ' . $mois)) {
    return 0;
  }
  return NULL;
}

/**
 * Extrait température, tension et poids du champ « Paramètre ».
 *
 * Exemples : "9,7800kg 38*3c", "110/80 37*6C TDR MALARIA +++",
 * "36*9 C  100/60 66KG700", "37*C".
 */
function registre_parametres(string $p): array {
  $out = ['temperature' => NULL, 'tension' => NULL, 'poids' => NULL];
  if (preg_match('/(?<![\d,.])(3[4-9]|4[0-2])\s*\*\s*(\d)?/', $p, $m)) {
    $out['temperature'] = (float) ($m[1] . '.' . ($m[2] ?? '0'));
  }
  if (preg_match('#(?<!\d)(\d{2,3})\s*/\s*(\d{2,3})(?!\d)#', $p, $m)
    && (int) $m[1] >= 50 && (int) $m[1] <= 260 && (int) $m[2] >= 30 && (int) $m[2] <= 160) {
    $out['tension'] = $m[1] . '/' . $m[2];
  }
  // "66KG700" (grammes collés après KG, sans espace : sinon "110KG 37*C"
  // donnerait 110,37 en avalant la température).
  if (preg_match('/(?<![\d,.])(\d{1,3})\s*KG(\d{1,3})(?![\d*,.])/i', $p, $m)) {
    $out['poids'] = (float) ($m[1] . '.' . $m[2]);
  }
  // "9,7800kg", "24,700KG", "57kg", ou en grammes "9900kg".
  elseif (preg_match('/(?<![\d,.])(\d{1,5}(?:[.,]\d+)?)\s*KG/i', $p, $m)) {
    $v = (float) str_replace(',', '.', $m[1]);
    if ($v >= 1000 && ctype_digit($m[1])) {
      $v = $v / 1000;
    }
    $out['poids'] = $v;
  }
  if ($out['poids'] !== NULL && ($out['poids'] <= 0 || $out['poids'] > 250)) {
    $out['poids'] = NULL;
  }
  return $out;
}

/**
 * Une ligne est-elle une vraie consultation (et pas une note libre /
 * ligne vide) ?
 */
function registre_is_consultation(array $r): bool {
  if ($r['nom'] !== '') {
    return TRUE;
  }
  // Sans nom : on garde si on a des données médicales et une identité minimale.
  return ($r['pathologie'] !== '' || $r['traitement'] !== '' || $r['parametre'] !== '')
    && ($r['sexe'] !== '' || $r['age'] !== '' || $r['adresse'] !== '');
}

/**
 * Texte « notes » de la consultation (tout ce qui n'a pas de champ dédié).
 */
function registre_notes(array $r): string {
  $lines = [];
  if ($r['parametre'] !== '') {
    $lines[] = 'Paramètres : ' . $r['parametre'];
  }
  if ($r['observation'] !== '') {
    $lines[] = 'Observation : ' . $r['observation'];
  }
  $obst = [];
  foreach (['dr' => 'DR', 'ag' => 'AG', 'dpa' => 'DPA'] as $k => $label) {
    if ($r[$k] !== '') {
      $v = $r[$k];
      if (preg_match('/^(\d{4}-\d{2}-\d{2}) 00:00:00$/', $v, $m)) {
        $v = date('d/m/Y', strtotime($m[1]));
      }
      $obst[] = "$label : $v";
    }
  }
  if ($obst) {
    $lines[] = implode(' / ', $obst);
  }
  $lines[] = 'Importé du registre Excel (N° ' . ($r['num'] !== '' ? $r['num'] : '-') . ', ligne ' . $r['_line'] . ')';
  return implode("\n", $lines);
}

/**
 * Clé d'import unique d'une consultation (stockée dans le titre).
 */
function registre_consultation_key(array $r, string $date): string {
  $num = preg_replace('/\D+/', '', $r['num']);
  return $num !== ''
    ? 'REG-' . $num . '-' . str_replace('-', '', $date)
    : 'REG-L' . $r['_line'] . '-' . str_replace('-', '', $date);
}
