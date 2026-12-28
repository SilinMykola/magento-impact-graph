<?php
namespace Acme\Demo\Test\Unit;
class FooTest { private $foo;
    protected function setUp(): void { $this->foo = $this->om->getObject(\Acme\Demo\Model\Foo::class); }
    public function testLoad() { $this->foo->load(1); }
}
