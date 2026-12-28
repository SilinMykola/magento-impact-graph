<?php
namespace Acme\Demo\Model;
use Acme\Demo\Api\FooInterface;
class Consumer {
    /** @var FooInterface */
    protected $foo;
    /** @var Broken\Doc\ */ private $broken;
    public function __construct(FooInterface $foo, private Bar $bar, private FooFactory $factory) { $this->foo = $foo; }
    public function viaInterface() { return $this->foo->load(1); }
    public function viaFactory() { return $this->factory->create()->load(1); }
    public function unrelated() { return $this->bar->load(1); }
    public function unknown($x) { return $x->load(1); }
}
