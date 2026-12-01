<?php

namespace OCA\JMAP\Tests\Unit\Adapter;

use OpenXPort\Adapter\NextcloudAddressbookAdapter;
use PHPUnit\Framework\TestCase;

class NextcloudAddressbookAdapterTest extends TestCase
{
    public function testGetUriReturnsMappedValue(): void
    {
        $adapter = new NextcloudAddressbookAdapter();
        $adapter->setAddressbook([
            'id' => '1',
            'uri' => 'contacts',
        ]);

        $this->assertSame('contacts', $adapter->getUri());
    }

    public function testGetNameUsesDisplaynameWhenDavNamespacedKeyIsPresent(): void
    {
        $adapter = new NextcloudAddressbookAdapter();
        $adapter->setAddressbook([
            'id' => '4',
            'uri' => 'mytestbook',
            'displayname' => 'My Fancy Book',
            '{DAV:}displayname' => 'My Fancy Book',
        ]);

        $this->assertSame('My Fancy Book', $adapter->getName());
    }

    public function testGetNameFallsBackToUriWithoutDavNamespacedKey(): void
    {
        $adapter = new NextcloudAddressbookAdapter();
        $adapter->setAddressbook([
            'id' => '4',
            'uri' => 'mytestbook',
            'displayname' => 'My Fancy Book',
        ]);

        $this->assertSame('mytestbook', $adapter->getName());
    }

    public function testGetShareWithReturnsNullWhenUnset(): void
    {
        $adapter = new NextcloudAddressbookAdapter();
        $adapter->setAddressbook(['id' => '4']);

        $this->assertNull($adapter->getShareWith());
    }

    public function testSetShareWithIsReturnedByGetShareWith(): void
    {
        $adapter = new NextcloudAddressbookAdapter();
        $adapter->setAddressbook(['id' => '4']);

        $shareWith = ['seconduser' => ['mayWrite' => true]];
        $adapter->setShareWith($shareWith);

        $this->assertSame($shareWith, $adapter->getShareWith());
    }
}
