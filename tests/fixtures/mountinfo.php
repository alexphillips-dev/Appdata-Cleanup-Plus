<?php

function acpFixtureMountInfo($mounts) {
  $table = "36 25 0:30 / / rw - ext4 /dev/root rw\n";
  $id = 20000;
  foreach ($mounts as $path => $dataset) {
    $path = str_replace(array("\\", " ", "\t", "\n"), array("\\134", "\\040", "\\011", "\\012"), $path);
    $table .= "$id 36 0:$id / $path rw - zfs $dataset rw\n";
    $id++;
  }
  return $table;
}
