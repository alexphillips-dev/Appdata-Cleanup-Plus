<?php
// Check calls and literal callback names without executing plugin code.
// PHP lint cannot detect a renamed helper whose callers still use its old name.
$callbackPositions = array('array_map'=>0, 'array_filter'=>1, 'array_reduce'=>1, 'array_walk'=>1,
  'array_walk_recursive'=>1, 'usort'=>1, 'uasort'=>1, 'uksort'=>1, 'preg_replace_callback'=>1,
  'call_user_func'=>0, 'call_user_func_array'=>0, 'is_callable'=>0, 'function_exists'=>0,
  'register_shutdown_function'=>0, 'set_error_handler'=>0, 'set_exception_handler'=>0);
function isLiteralCallbackArgument($tokens, $index, $callbackPositions) {
  if (!in_array($tokens[$index-1] ?? null, array('(', ','), true) ||
      !in_array($tokens[$index+1] ?? null, array(')', ','), true)) return false;
  $depth = 0;
  $position = 0;
  for ($i = $index - 1; $i >= 0; $i--) {
    $token = $tokens[$i];
    if (in_array($token, array(')', ']', '}'), true)) $depth++;
    if ($depth === 0 && $token === ',') $position++;
    if ($depth === 0 && $token === '(') {
      $callee = $tokens[$i-1] ?? null;
      $operator = $tokens[$i-2] ?? null;
      if (!is_array($callee) || !in_array($callee[0], array(T_STRING, T_NAME_FULLY_QUALIFIED), true) ||
          (is_array($operator) && in_array($operator[0], array(T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW, T_FUNCTION), true))) return false;
      return ($callbackPositions[strtolower(ltrim($callee[1], '\\'))] ?? null) === $position;
    }
    if (in_array($token, array('(', '[', '{'), true)) {
      if ($depth === 0) return false;
      $depth--;
    }
  }
  return false;
}
$root = $argv[1] ?? dirname(__DIR__) . '/source';
$definitions = $calls = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
  if (!$file->isFile() || !preg_match('/\.(php|page)$/', $file->getFilename())) continue;
  $source = preg_replace('/<\?(?!php|=|xml)/i', '<?php ', file_get_contents($file->getPathname()));
  $tokens = array_values(array_filter(token_get_all($source), function($token) {
    return !is_array($token) || !in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true);
  }));
  $depth = 0; $classDepths = array(); $pendingClass = false; $parens = 0;
  foreach ($tokens as $index=>$token) {
    $previous = $tokens[$index-1] ?? null;
    if (is_array($token) && in_array($token[0], array(T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM), true) && !(is_array($previous) && $previous[0] === T_DOUBLE_COLON)) $pendingClass = true;
    if ($pendingClass && $token === '(') $parens++;
    if ($pendingClass && $token === ')') $parens--;
    if ($token === '{' || (is_array($token) && in_array($token[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) {
      $depth++;
      if ($pendingClass && !$parens) { $classDepths[$depth] = true; $pendingClass = false; }
    }
    if ($token === '}') { unset($classDepths[$depth]); $depth--; }
    if (!is_array($token)) continue;
    $literal = $token[0] === T_CONSTANT_ENCAPSED_STRING;
    if (!$literal && !in_array($token[0], array(T_STRING, T_NAME_FULLY_QUALIFIED), true)) continue;
    $name = strtolower(ltrim($literal ? substr($token[1], 1, -1) : $token[1], '\\'));
    if (!preg_match('/^(?:appdatacleanupplus|acp)[a-z0-9_]+$/D', $name)) continue;
    if ($literal) {
      if (!isLiteralCallbackArgument($tokens, $index, $callbackPositions)) continue;
      $calls[$name] = $file->getPathname() . ':' . $token[2];
      continue;
    }
    $before = $previous;
    if ((is_array($before) ? $before[1] : $before) === '&') $before = $tokens[$index-2] ?? null;
    if (is_array($before) && $before[0] === T_FUNCTION) {
      if (!$classDepths) $definitions[$name] = true;
      continue;
    }
    if (is_array($previous) && in_array($previous[0], array(T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW), true)) continue;
    if (($tokens[$index+1] ?? null) === '(') $calls[$name] = $file->getPathname() . ':' . $token[2];
  }
}
$missing = array_diff_key($calls, $definitions);
foreach ($missing as $name=>$location) fwrite(STDERR, $location . ': undefined plugin function ' . $name . "\n");
if ($missing) exit(1);
echo 'check_php_functions: ' . count($definitions) . ' definitions; plugin calls and literal callbacks resolve.' . PHP_EOL;
