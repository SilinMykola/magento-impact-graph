<?php
namespace Acme\Demo\Plugin; class FooPlugin { public function afterLoad($s, $r) { return $this->help($r); } private function help($r) { return $r; } }
