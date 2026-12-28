<?php
namespace Acme\Demo\Model;
class Foo implements \Acme\Demo\Api\FooInterface {
    public function __construct(private \Magento\Framework\Event\ManagerInterface $events) {}
    public function load(int $id) {
        $this->events->dispatch('acme_foo_load', []);
        return $id + 1;
    }
    public function other() { return 1; }
}
