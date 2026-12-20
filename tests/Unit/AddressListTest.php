<?php

use Joomla\Component\Regforms\Site\Service\AddressList;
use PHPUnit\Framework\TestCase;

class AddressListTest extends TestCase
{
    public function testSeparatorsAreCommasSemicolonsSpacesAndLineBreaks(): void
    {
        $this->assertSame(['a@x.org', 'b@x.org', 'c@x.org', 'd@x.org'], AddressList::split(" a@x.org, b@x.org;c@x.org\r\n d@x.org ,, "));
        $this->assertSame([], AddressList::split(''));
        $this->assertSame([], AddressList::split(null));
    }

    public function testValidKeepsOrderAndListsACaseVariantOnce(): void
    {
        $this->assertSame(['Office@X.org', 'b@x.org'], AddressList::valid('Office@X.org, b@x.org, office@x.org, not-an-address'));
    }

    public function testInvalidNamesEveryEntryThatIsNotAnAddress(): void
    {
        $this->assertSame(['office', 'a@', '@x.org'], AddressList::invalid('office, a@, b@x.org, @x.org'));
        $this->assertSame([], AddressList::invalid('a@x.org b@x.org'));
    }

    public function testNormaliseStoresTheValidOnesCommaSeparatedOrNull(): void
    {
        $this->assertSame('a@x.org, b@x.org', AddressList::normalise("a@x.org;\nb@x.org, A@x.org"));
        $this->assertNull(AddressList::normalise(' , '));
        $this->assertNull(AddressList::normalise('nope'));
    }
}
