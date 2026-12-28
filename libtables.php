<?php

/* * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * *
 * Libtables4: framework for building web-applications on relational databases *
 * Version 4.0.0-alpha / Copyright (C) 2024  Bart Noordervliet, MMVI           *
 *                                                                             *
 * This program is free software: you can redistribute it and/or modify        *
 * it under the terms of the GNU Affero General Public License as              *
 * published by the Free Software Foundation, either version 3 of the          *
 * License, or (at your option) any later version.                             *
 *                                                                             *
 * This program is distributed in the hope that it will be useful,             *
 * but WITHOUT ANY WARRANTY; without even the implied warranty of              *
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the               *
 * GNU Affero General Public License for more details.                         *
 *                                                                             *
 * You should have received a copy of the GNU Affero General Public License    *
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.       *
 * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * */

if (session_status() !== PHP_SESSION_ACTIVE) {
  if (headers_sent()) error_log('Libtables error: need to start session but headers already sent for request "' . $_SERVER['REQUEST_URI'] . '?' . $_SERVER['QUERY_STRING'] . '"');
  else session_start();
}
require('config.php');
if (is_file(dirname(__FILE__) . '/local.php')) {
  if (is_readable(dirname(__FILE__) . '/local.php')) include(dirname(__FILE__) . '/local.php');
  else error_log("Libtables error: local.php exists but is not readable for the PHP user");
}

$tables = [];
define("LT_SHOW", 0);
define("LT_HIDE", 1);
define("LT_DISABLE", 2);

function lt_setvar($name, $value, $internal = false) {
  if (!$internal && !preg_match('/^[a-zA-Z][a-zA-Z0-9]*(:[-A-Za-z0-9+\/]*={0,3})?$/', $name)) throw new Exception("invalid variable name '$name' used in lt_setvar");
  if ($value === null) unset($_SESSION[$name]);
  else $_SESSION[$name] = $value;
}
function lt_getvar($name, $default = null) {
  global $tab;
  if (isset($_SESSION["$name:$tab"])) return $_SESSION["$name:$tab"];
  if (isset($_SESSION[$name])) return $_SESSION[$name];
  if ($default === null) throw new Exception("undefined libtables variable '$name' used in block");
  return $default;
}
function lt_isvar($name) {
  global $tab;
  if (isset($_SESSION[$name])) return true;
  if (isset($_SESSION["$name:$tab"])) return true;
  return false;
}
function lt_table() {
  print "Calling lt_table() directly is no longer valid in Libtables 4";
}
function lt_control() {
  print "Calling lt_control() directly is no longer valid in Libtables 4";
}
function lt_text() {
  print "Calling lt_text() directly is no longer valid in Libtables 4";
}
function lt_insert() {
  print "Calling lt_insert() directly is no longer valid in Libtables 4";
}


function _lt_control($tag, $options) {
  global $basename;

  $divstr = ' <div id="block_' . $basename . '_' . $tag . '" class="lt-control" data-source="' . $basename . ':' . $tag . '"';
  $divstr .= ' data-options="' . base64_encode(json_encode($options)) . '"></div>';
  print $divstr;
}

function _lt_text($tag, $query, $format, $options = []) {
  global $basename;

  if (empty($options['class']['div'])) $divclasses = 'lt-div-text';
  else $divclasses = 'lt-div-text ' . $options['class']['div'];

  print '<div id="block_' . $basename . '_' . $tag . '" class="' . $divclasses . '" data-source="' . $basename . ':' . $tag . '">';
  if (isset($options['allowhtml']) && $options['allowhtml']) print lt_query_to_string($query, $format);
  else print htmlspecialchars(lt_query_to_string($query, $format));
  print "</div>\n";
}

function _lt_table($tag, $title, $query, $options = []) {
  global $lt_settings;
  global $basename; // Set by lt_print_block()
  global $block_options; // Set by lt_print_block()

  if (!empty($options['class']['div'])) $divclasses = 'lt-div ' . $options['class']['div'];
  else $divclasses = 'lt-div';

  $divstr = ' <div id="block_' . $basename . '_' . $tag . '" class="' . $divclasses . '" data-source="' . $basename . ':' . $tag . '"';

  if (!empty($options['embed'])) {
    $table = [];
    $table['block'] = $basename;
    $table['tag'] = $tag;
    $table['title'] = $title;
    $table['query'] = $query;
    $table['options'] = $options;

    $data = prepare_table($table);
    if (!empty($data['error'])) {
      print '<p>Error: ' . $data['error'] . '</p>';
      return;
    }
    $divstr .= ' data-embedded="' . "\n" . chunk_split(base64_encode(json_encode($data)), 79, "\n") . '"';
  }

  if (!empty($block_options['active'])) $divstr .= ' data-active="' . $block_options['active'] . '"';

  print $divstr . '>Loading table ' . $tag . "...</div>\n";
}

function _lt_search($tag, $options) {
  global $basename;

  if (empty($options['target'])) {
    error_log('Libtables error: block ' . $basename . ' search ' . $tag . ' has no target defined');
    return;
  }

  $divstr = ' <div id="block_' . $basename . '_' . $tag . '" class="lt-search" data-source="' . $basename . ':' . $tag . '"';
  $divstr .= ' data-options="' . base64_encode(json_encode($options)) . '"></div>';
  print $divstr;
}

function prepare_table($table) {
  $ret = [];
  if (is_array($table['query'])) { // Type 'insert'
    $ret['headers'] = $table['query'];
    $ret['rowcount'] = -1;
  }
  elseif (isset($table['options']['export']['nopreview']) && $table['options']['export']['nopreview']) {
    $ret = lt_query($table['query'] . ' LIMIT 0');
    $ret['rowcount'] = lt_query_single('SELECT COUNT(*) FROM (' . $table['query'] . ') AS tmp');
  }
  elseif (isset($table['condition']) && ($con = lt_condition($table['condition'])) && ($con[count($con)-1] != LT_SHOW)) { // Yes, ugh, I know
    $ret['condition'] = $con;
    $ret['rowcount'] = -1;
  }
  elseif (strpos($table['query'], 'WHERE FALSE') && !empty($_SESSION['search_' . $table['block'] . '_' . $table['tag'] . '_where'])) {
    if (empty($_SESSION['search_' . $table['block'] . '_limit'])) $limit = '';
    else $limit = ' LIMIT ' . $_SESSION['search_' . $table['block'] . '_limit'];
    $ret = lt_query(
      str_replace(
        'WHERE FALSE',
        'WHERE ' . $_SESSION['search_' . $table['block'] . '_' . $table['tag'] . '_where'], $table['query']
      ) . $limit,
      0,
      $_SESSION['search_' . $table['block'] . '_' . $table['tag'] . '_values']
    );
    if ($limit && !empty($ret['rows']) && count($ret['rows']) == $_SESSION['search_' . $table['block'] . '_limit']) {
      $ret['total'] = lt_query_single("SELECT count(*) FROM (" .
        str_replace(
          'WHERE FALSE',
          'WHERE ' . $_SESSION['search_' . $table['block'] . '_' . $table['tag'] . '_where'], $table['query']
        ) .
      ") as sub", $_SESSION['search_' . $table['block'] . '_' . $table['tag'] . '_values']);
    }
  }
  else $ret = lt_query($table['query']);
  if (isset($ret['error'])) {
    $ret['error'] = 'Query for table ' . $table['title'] . ' in block ' . $table['block'] . " returned error: " . $ret['error'];
    return $ret;
  }
  $ret['block'] = $table['block'];
  $ret['tag'] = $table['tag'];
  if (!empty($table['options']['titlequery'])) $ret['title'] = lt_query_single($table['options']['titlequery']);
  elseif (!is_null($table['title'])) $ret['title'] = lt_replace_params($table['title']);
  $ret['options'] = prepare_options($table['options']);
  if (empty($lt_settings['checksum']) || ($lt_settings['checksum'] == 'php')) $ret['crc'] = crc32(json_encode($ret['rows'] ?? [], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PARTIAL_OUTPUT_ON_ERROR));
  elseif ($lt_settings['checksum'] == 'psql') {
    $ret['crc'] = lt_query_single("SELECT md5(string_agg(q::text, '')) FROM (" . $table['query'] . ") AS q)");
    if (strpos($ret['crc'], 'Error:') === 0) {
      $ret['error'] = '<p>Checksum query for table ' . $table['title'] . ' in block ' . $table['block'] . ' returned error: ' . substr($ret['crc'], 6);
    }
  }
  return $ret;
}

function get_selectoptions($query, $params = []) {
  global $dbh;

  $ret = [];
  if (!($res = $dbh->prepare($query))) {
    $ret['error'] = $dbh->errorInfo()[2];
    return $ret;
  }
  try { lt_bind_params($res, $query, $params); } catch (Exception $e) {
    $ret['error'] = $e->getMessage();
    return $ret;
  }
  // List-shaped $params are positional values for ? placeholders (the
  // editsearch mode passes one); named $params entries were already bound
  // by lt_bind_params(). execute() must be called without an array: drivers
  // discard previously bound values when execute() receives one, which used
  // to silently drop the session-bound named placeholders.
  if (array_is_list($params) && $params) {
    foreach ($params as $i => $value) $res->bindValue($i + 1, $value);
  }
  if (!$res->execute()) {
    $ret['error'] = $res->errorInfo()[2];
    return $ret;
  }
  $ret['items'] = $res->fetchAll(\PDO::FETCH_NUM);
  $ret['crc'] = crc32(json_encode($ret['items'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PARTIAL_OUTPUT_ON_ERROR));
  return $ret;
}

function prepare_options($options) {
  $tables = [];

  if (!empty($options['edit'])) {
    foreach ($options['edit'] as $idx => &$edit) {
      if (!is_numeric($idx)) continue;
      if (is_string($edit)) $edit = [ 'target' => $edit ];
      else {
        if (isset($edit[0])) { $edit['target'] = $edit[0]; unset($edit[0]); }
        if (isset($edit[1])) { $edit['query'] = $edit[1]; unset($edit[1]); }
        unset($edit['sqlfunction']);
        unset($edit['phpfunction']);
        if (isset($edit['query']) && (empty($edit['type']) || ($edit['type'] != 'search'))) {
          $ret = get_selectoptions($edit['query']);
          if (!empty($ret['error'])) error_log('Libtables error: ' . $ret['error']);
          else $edit['list'] = $ret;
        }
      }
      if (!isset($edit['required'])) {
        list($table, $column) = explode('.', $edit['target']);
        if (empty($table) || empty($column)) {
          error_log('Libtables error: invalid target specification: ' . json_encode($edit));
        }
        else {
          if (!isset($tables[$table])) $tables[$table] = lt_col_nullable($table);
          // An unresolvable column is a misconfiguration: required-ness is
          // not inferred from missing data, the diagnostic is the signal.
          if (!isset($tables[$table][$column])) {
            error_log("Libtables error: table $table column $column not found in nullable query");
          }
          elseif (!$tables[$table][$column]) $edit['required'] = true;
        }
      }
    }
  }
  if (!empty($options['insert'])) {
    foreach ($options['insert'] as $idx => &$insert) {
      if (!is_numeric($idx)) continue;
      if (is_bool($insert)) continue; // An insert can be set to FALSE to negate a setting included from edit
      if (is_string($insert)) $insert = [ 'target' => $insert ];
      else {
        if (isset($insert[0])) { $insert['target'] = $insert[0]; unset($insert[0]); }
        if (isset($insert[1])) { $insert['query'] = $insert[1]; unset($insert[1]); }
        unset($insert['sqlfunction']);
        unset($insert['phpfunction']);
        if (isset($insert['query'])) {
          $ret = get_selectoptions($insert['query']);
          if (!empty($ret['error'])) error_log('Libtables error: ' . $ret['error']);
          else $insert['list'] = $ret;
        }
      }
      if (!isset($insert['required'])) {
        list($table, $column) = explode('.', $insert['target']);
        if (empty($table) || empty($column)) {
          error_log('Libtables error: invalid target specification: ' . json_encode($insert));
        }
        else {
          if (!isset($tables[$table])) $tables[$table] = lt_col_nullable($table);
          // An unresolvable column is a misconfiguration: required-ness is
          // not inferred from missing data, the diagnostic is the signal.
          if (!isset($tables[$table][$column])) {
            error_log("Libtables error: table $table column $column not found in nullable query");
          }
          elseif (!$tables[$table][$column]) $insert['required'] = true;
        }
      }
    }
  }
  if (!empty($options['tableaction']['sqlcondition'])) $options['tableaction']['sqlcondition'] = (lt_query_count($options['tableaction']['sqlcondition']) > 0);
  if (!empty($options['selectany'])) {
    $sa = $options['selectany'];
    if (!empty($sa['id'])) $tmp = lt_query('SELECT ' . $sa['fields'][1] . ' FROM ' . $sa['linktable'] . ' WHERE ' . $sa['fields'][0] . ' = ' . $sa['id']);
    else $tmp = lt_query('SELECT ' . $sa['fields'][1] . ' FROM ' . $sa['linktable'] . ' WHERE ' . $sa['fields'][0] . ' = ?');
    $options['selectany']['links'] = array_column($tmp['rows'], 0);
  }

  return $options;
}

function lt_col_nullable($table) {
  global $dbh;
  $result = [];

  if (!($dbtype = $dbh->getAttribute(\PDO::ATTR_DRIVER_NAME))) error_log('Libtables error: unable to query SQL server type');
  if ($dbtype == 'mysql') {
    if (!($res = $dbh->query("DESC $table"))) error_log('Libtables error: SQL-error: ' . $dbh->errorInfo()[2]);
    foreach ($res as $row) {
      $result[$row['Field']] = $row['Null']=="YES" ? true : ($row['Default']===null?false:true);
    }
  }
  elseif ($dbtype == 'sqlite') {
    if (!($res = $dbh->query("PRAGMA table_info($table)"))) error_log('Libtables error: SQL-error: ' . $dbh->errorInfo()[2]);
    foreach ($res as $row) {
      $result[$row['name']] = $row['notnull']?false:true;
    }
  }
  elseif ($dbtype == 'pgsql') {
    if (!($res = $dbh->query("SELECT column_name, is_nullable, column_default FROM information_schema.columns WHERE table_name = '$table'"))) error_log('Libtables error: SQL-error: ' . $dbh->errorInfo()[2]);
    foreach ($res as $row) {
      $result[$row['column_name']] = $row['is_nullable']=='YES'? true : (empty($row['column_default'])?false:true);
    }
  }
  if (empty($result)) error_log("Libtables error: lt_col_nullable('$table') failed to produce results");
  return $result;
}

function lt_block_exists($name) {
  global $lt_settings;
  $blocks = $lt_settings['blocks_dir'];
  if (is_file($blocks . $name . '.yml')) return true;
  if (is_file($blocks . $name . '.php')) return true;
  if (is_file($blocks . $name . '.html')) return true;
  return false;
}

function lt_print_block($block, $options = array()) {
  global $lt_settings;
  global $basename;
  global $block_options;
  global $mch; // May be used in block definitions

  if (isset($lt_settings['access_control'])) {
    if (isset($lt_settings['access_control']['lt_var'])) {
      if (!lt_isvar($lt_settings['access_control']['lt_var'])) fatalerr("You are not logged in");
    }
  }

  $basename_prev = $basename;
  $basename = $block;
  $block_options = $options;
  if (!isset($block_options['nowrapper'])) $block_options['nowrapper'] = false;

  if (is_array($lt_settings['blocks_dir'])) $dirs = $lt_settings['blocks_dir'];
  else $dirs[] = $lt_settings['blocks_dir'];

  if (!$block_options['nowrapper']) {
    print '<div id="block_' . $basename . '" class="lt-block';
    if (!empty($block_options['class'])) print ' ' . $block_options['class'];
    print "\">\n";
  }

  foreach($dirs as $dir) {
    if (file_exists($dir . $basename . '.html')) {
      readfile($dir . $basename . '.html');
      if (!$block_options['nowrapper']) print "</div>\n";
      $basename = $basename_prev;
      return;
    }
    if (file_exists($dir . $basename . '.yml')) {
      if (!function_exists('yaml_parse_file')) {
        print "YAML block found but the PHP YAML parser is not installed";
        $basename = $basename_prev;
        return;
      }
      $yaml = yaml_parse_file($dir . $basename . '.yml', -1);
      if ($yaml === false) error_log("YAML syntax error in block $basename; see PHP error log for more information");
      else {
        $n = 0;
        foreach ($yaml as $item) {
          if (is_null($item)) {
            error_log("Empty YAML document found in block $basename");
            continue;
          }
          if (is_string($item)) {
            print $item;
            continue;
          }
          $n += 1;
          if (!isset($item['type'])) {
            if (isset($item['columns'])) $item['type'] = 'insert';
            elseif (isset($item['format'])) $item['type'] = 'text';
            elseif (isset($item['query'])) $item['type'] = 'table';
            elseif (isset($item['html'])) $item['type'] = 'html';
            elseif (isset($item['condition'])) $item['type'] = 'condition';
            else $item['type'] = 'control';
          }
          if (!isset($item['tag'])) $item['tag'] = "$n";
          if (!isset($item['options'])) $item['options'] = [];
          switch ($item['type']) {
            case 'table':
              _lt_table($item['tag'], $item['title']??null, $item['query'], $item['options']);
              break;
            case 'insert':
              _lt_table($item['tag'], $item['title']??null, $item['columns'], $item['options']);
              break;
            case 'search':
              _lt_search($item['tag'], $item['options']);
              break;
            case 'control':
              _lt_control($item['tag'], $item['options']);
              break;
            case 'text':
              _lt_text($item['tag'], $item['query'], $item['format'], $item['options']);
              break;
            case 'html':
              print $item['html'];
              break;
            case 'condition':
              $result = lt_condition($item['condition']);
              if ($result[1] != LT_SHOW) {
                if (is_string($result[1])) print $result[1];
                return true;
              }
              break;
            default:
              error_log("Libtables error: invalid item type '{$item['type']}' in block $block");
              return false;
          }
        }
      }
      if (!$block_options['nowrapper']) print "</div>\n";
      $basename = $basename_prev;
      if ($n >= 1) return true;
      return false;
    }
    if (file_exists($dir . $basename . '.php')) {
      try {
        $ret = include $dir . $basename . '.php';
      } catch (Exception $e) {
        error_log("PHP error in block $basename: " . $e->getMessage());
        return false;
      }
      if (is_string($ret)) {
        error_log("Error: $ret");
        return false;
      }
      if (!$block_options['nowrapper']) print "</div>\n";
      $basename = $basename_prev;
      return true;
    }
  }

  error_log("Block $basename not found in blocks_dir " . implode(", ", $dirs));
  if (!$block_options['nowrapper']) print "</div>\n";
  $basename = $basename_prev;
  return false;
}

function lt_condition($condition, $row = null) {
  $bare = (count($condition) == 1); // A one-element condition means "show if truthy"
  if (in_array(count($condition), [ 1, 3 ])) array_push($condition, LT_HIDE);
  if (is_string($condition[0])) {
    if (strpos($condition[0], ':') !== FALSE) { $condition[0] = lt_replace_params($condition[0], TRUE); }
    if ((strpos($condition[0], '#') !== FALSE) && !$row) return $condition; // Needs to be evaluated clientside
  }
  if (count($condition) == 2) {
    if ($condition[0]) {
      $condition[0] = TRUE;
      if ($bare) $condition[1] = LT_SHOW; // [expr] shows when truthy instead of hiding
    }
    else $condition[0] = FALSE;
    return $condition;
  }
  if (count($condition) != 4) {
    error_log('Libtables: invalid condition: ' . json_encode($condition));
    return [ FALSE, LT_HIDE ]; // Fail safe by not loading the table
  }
  if (is_string($condition[2])) {
    if (strpos($condition[2], ':') !== FALSE) { $condition[2] = lt_replace_params($condition[2], TRUE); }
    if ((strpos($condition[2], '#') !== FALSE) && !$row) return $condition; // Needs to be evaluated clientside
  }
  if (lt_condition_array($condition, $row)) return [ TRUE, LT_SHOW ];
  return [ FALSE, $condition[3] ];
}
function lt_condition_array($condition, $row = null) {
  $left = $row?lt_replace_hashes($condition[0], $row):$condition[0];
  $right = $row?lt_replace_hashes($condition[2], $row):$condition[2];
  switch ($condition[1]) {
    case '==': return ($left == $right);
    case '!=': return ($left != $right);
    case '<=': return ($left <= $right);
    case '<': return ($left < $right);
    case '>=': return ($left >= $right);
    case '>': return ($left > $right);
    case 'regex':
      // Patterns are JS-style bare regexes: they are wrapped in preg
      // delimiters (escaping any '/') so the same pattern can be evaluated
      // clientside and here. Delimited patterns like '/b/' therefore match
      // the literal string '/b/'.
      $res = preg_match('/' . str_replace('/', '\/', $right) . '/', $left);
      if ($res === FALSE) error_log('Invalid regex in rowaction condition');
      return $res;
    case '!regex':
      $res = preg_match('/' . str_replace('/', '\/', $right) . '/', $left);
      if ($res === FALSE) error_log('Invalid regex in rowaction condition');
      return ($res === 0);
    default: error_log('Invalid comparison in rowaction condition');
      return FALSE;
  }
}

function lt_replace_hashes($str, $row) {
  if (empty($row) || !is_string($str)) return $str;
  if (strpos($str, '#') !== FALSE) {
    $str = str_replace('#id', $row[0], $str);
    // The (?!\d) lookahead keeps '#' . $i from matching inside a longer
    // placeholder such as '#10' when the row has fewer columns than that
    // index: the placeholder is left as-is instead of being mangled.
    for ($i = count($row)-1; $i >= 0; $i--) {
      $str = preg_replace_callback('/#' . $i . '(?!\d)/',
        function () use ($row, $i) { return (string)($row[$i] ?? ''); }, $str);
    }
  }
  return $str;
}
function lt_replace_params($str, $strict = FALSE) {
  return preg_replace_callback("/(^| ):([a-z_]+)/",
    function ($matches) use ($strict) {
      if ($strict) return $matches[1] . lt_getvar($matches[2], '');
      if (lt_isvar($matches[2])) return $matches[1] . lt_getvar($matches[2]);
      return $matches[1] . $matches[2];
    },
    $str
  );
}

function lt_bind_params($stmt, $query, $params = []) {
  if (!preg_match_all("/[ (,]:([a-z_]+)/", $query, $matches)) return;
  foreach ($matches[1] as $param) {
    // array_key_exists, not isset(): an explicit null binds as SQL NULL.
    // Session variables keep isset() semantics — lt_setvar('x', null)
    // unsets (the library's idiom for clearing variables), so a null
    // cannot hide in the session.
    if (array_key_exists($param, $params)) $value = $params[$param];
    elseif (lt_isvar($param)) $value = lt_getvar($param);
    else throw new Exception("Undefined libtables variable '$param' used in query");
    if (is_bool($value)) $stmt->bindValue(":$param", $value, PDO::PARAM_BOOL);
    elseif (is_null($value)) $stmt->bindValue(":$param", $value, PDO::PARAM_NULL);
    elseif (is_int($value)) $stmt->bindValue(":$param", $value, PDO::PARAM_INT);
    else $stmt->bindValue(":$param", $value);
  }
}

function lt_query($query, $id = 0, $params = []) {
  global $dbh;
  $ret = array();

  $start = microtime(TRUE);

  if (!($res = $dbh->prepare($query))) {
    $ret['error'] = $dbh->errorInfo()[2];
    return $ret;
  }
  try { lt_bind_params($res, $query, $params); } catch (Exception $e) {
    $ret['error'] = $e->getMessage();
    return $ret;
  }
  if (!$res->execute()) {
    $ret['error'] = $res->errorInfo()[2];
    return $ret;
  }

  $ret['querytime'] = intval((microtime(TRUE)-$start)*1000);

  if ($id) {
    $ret['rows'] = [];
    while ($row = $res->fetch(PDO::FETCH_NUM)) {
      if ($row[0] == $id) {
        $ret['rows'][0] = $row;
        break;
      }
    }
    if (empty($ret['rows'][0])) $ret['error'] = 'row id ' . $id . ' not found';
  }
  else {
    $ret['headers'] = array();
    $ret['types'] = array();
    for ($i = 0; $i < $res->columnCount(); $i++) {
      $col = $res->getColumnMeta($i);
      $ret['headers'][] = $col['name'];
      $ret['types'][] = $col['native_type'];
    }
    $ret['rows'] = $res->fetchAll(PDO::FETCH_NUM);
    $ret['tables'] = lt_tables_from_query($query);

    // Do datatype correction because PHP PDO is dumb about floating point values
    for ($i = 0; $i < $res->columnCount(); $i++) {
      if (substr($ret['types'][$i], 0, 5) == 'float') {
        foreach ($ret['rows'] as &$row) $row[$i] = floatval($row[$i]);
      }
    }
  }

  return $ret;
}

function lt_query_to_string($query, $format, $params = []) {
  global $dbh;
  global $block_options; // Set by lt_print_block()

  if (!($res = $dbh->prepare($query))) {
    return "SQL-error: " . $dbh->errorInfo()[2];
  }
  try { lt_bind_params($res, $query, $params); } catch (Exception $e) {
    return "SQL parameter error: " . $e->getMessage();
  }
  if (!$res->execute()) {
    return "SQL-error: " . $res->errorInfo()[2];
  }

  if (!$res->rowCount()) return "Query for lt_query_to_string() did not return any rows";
  if (!$res->columnCount()) return "Query for lt_query_to_string() did not return any columns";

  $n = 0;
  $ret = "";
  while ($row = $res->fetch(PDO::FETCH_NUM)) {
    $str = $format;
    $n++;
    $str = str_replace('#id', $row[0], $str);
    for ($i = $res->columnCount()-1; $i >= 0; $i--) {
      $str = str_replace('#'.$i, $row[$i], $str);
    }
    $str = str_replace('##', $n, $str);
    $ret .= $str;
  }
  return $ret;
}

function lt_query_single($query, $params = []) {
  global $dbh;

  if (!($res = $dbh->prepare($query))) {
    error_log("Libtables error: query prepare failed: " . $dbh->errorInfo()[2]);
    return null;
  }
  try { lt_bind_params($res, $query, $params); } catch (Exception $e) {
    error_log("Libtables error: " . $e->getMessage());
    return null;
  }
  if (!$res->execute()) {
    error_log("Libtables error: query execute failed: " . $res->errorInfo()[2]);
    return null;
  }
  if (!($row = $res->fetch(PDO::FETCH_NUM))) return null;
  return $row[0];
}

function lt_query_row($query, $params = []) {
  global $dbh;

  if (!($res = $dbh->prepare($query))) {
    error_log("Libtables error: query prepare failed: " . $dbh->errorInfo()[2]);
    return null;
  }
  try { lt_bind_params($res, $query, $params); } catch (Exception $e) {
    error_log("Libtables error: " . $e->getMessage());
    return null;
  }
  if (!$res->execute()) {
    error_log("Libtables error: query execute failed: " . $res->errorInfo()[2]);
    return null;
  }
  if (!($row = $res->fetch())) return null;
  return $row;
}

function lt_query_rows($query, $params = []) {
  global $dbh;

  if (!($res = $dbh->prepare($query))) {
    error_log("Libtables error: query prepare failed: " . $dbh->errorInfo()[2]);
    return null;
  }
  try { lt_bind_params($res, $query, $params); } catch (Exception $e) {
    error_log("Libtables error: " . $e->getMessage());
    return null;
  }
  if (!$res->execute()) {
    error_log("Error: query execute failed: " . $res->errorInfo()[2]);
    return null;
  }
  return $res->fetchAll(PDO::FETCH_NUM);
}

function lt_query_foreach_row($query, $function, $params = []) {
  global $dbh;

  if (!($res = $dbh->prepare($query))) {
    error_log("Libtables error: query prepare failed: " . $dbh->errorInfo()[2]);
    return null;
  }
  try { lt_bind_params($res, $query, $params); } catch (Exception $e) {
    error_log("Libtables error: " . $e->getMessage());
    return null;
  }
  if (!$res->execute()) {
    error_log("Error: query execute failed: " . $res->errorInfo()[2]);
    return null;
  }
  while ($row = $res->fetch()) $function($row);
}

function lt_tables_from_query($query) {
  if (!preg_match_all('/(?:from|join)\s+([^(\s]+)/i', $query, $matches)) return [];
  return array_keys(array_flip($matches[1]));
}

function lt_query_check($query, $params = []) {
  global $dbh;

  if (!($res = $dbh->prepare($query))) {
    error_log("Libtables error: query prepare failed: " . $dbh->errorInfo()[2]);
    return false;
  }
  try { lt_bind_params($res, $query, $params); } catch (Exception $e) {
    error_log("Libtables error: " . $e->getMessage());
    return false;
  }
  if (!$res->execute()) {
    error_log("Libtables error: query execute failed: " . $res->errorInfo()[2]);
    return false;
  }
  if (!($row = $res->fetch(PDO::FETCH_NUM))) return false;

  return true;
}

function lt_query_count($query, $params = []) {
  global $dbh;

  $query = 'SELECT COUNT(*) FROM (' . $query . ') AS tmp';
  if (!($res = $dbh->prepare($query))) {
    error_log("Libtables error: query prepare failed: " . $dbh->errorInfo()[2]);
    return -1;
  }
  try { lt_bind_params($res, $query, $params); } catch (Exception $e) {
    error_log("Libtables error: " . $e->getMessage());
    return -1;
  }
  if (!$res->execute()) {
    error_log("Libtables error: query execute failed: " . $res->errorInfo()[2]);
    return -1;
  }
  if (!($row = $res->fetch())) return -1;
  if (!is_numeric($row[0])) return -1;
  return $row[0]+0;
}

function lt_update_count($query, $params = []) {
  global $dbh;

    if (!($res = $dbh->prepare($query))) {
      error_log("Libtables error: query prepare failed: " . $dbh->errorInfo()[2]);
      return -1;
    }
    try { lt_bind_params($res, $query, $params); } catch (Exception $e) {
      error_log("Libtables error: " . $e->getMessage());
      return -1;
    }
    if (!$res->execute()) {
      error_log("Libtables error: query execute failed: " . $res->errorInfo()[2]);
      return -1;
    }
    return $res->rowCount();
}

function dbg($var) {
  return var_export($var, true);
}
