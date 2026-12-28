<?php
namespace Acme\Demo\Model\Foo; class Interceptor extends \Acme\Demo\Model\Foo { public function load(int $id) { return parent::load($id); } }
