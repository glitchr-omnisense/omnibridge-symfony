<?php

namespace Omnibridge\Symfony\Tests\Omnibase;

use Base\Field\Upload\Dropzone;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * A drop zone's addresses (/ux/dropzone/...) are answered by the core's Base\Field\Upload\Dropzone: the controller was
 * never registered, so each file dropped answered 500. The file itself is not sent here (move_uploaded_file() takes
 * only what PHP received over HTTP): the answers are the refusals, given once the token was read.
 *
 * Needs the core and a host kernel: run in the omnibase harness, as LayoutSettingListTypeTest.
 */
class DropzoneControllerTest extends KernelTestCase
{
    protected function setUp(): void
    {
        if (!class_exists('App\\Kernel') || !class_exists(Dropzone::class)) {
            self::markTestSkipped('Requires omnisense/omnibase and a host application kernel (the omnibase harness).');
        }

        self::bootKernel();
    }

    public function testAFileIsReceived(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $dropzone = static::getContainer()->get(Dropzone::class);

        $this->assertSame($dropzone->store('none', null)->body, $this->answer('/ux/dropzone/none', $session)->getContent(), 'an address without its token');

        $asked = $this->answer('/ux/dropzone/'.$this->data($session), $session)->getContent();
        $this->assertSame(static::getContainer()->get('translator')->trans('fileupload.error.no_file', [], 'fields'), $asked, 'the token holds: the file is what is missing');
    }

    public function testAKeptFileIsShownAndRemoved(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $data = $this->data($session);
        $uuid = 'a3bb189e-8bf9-4888-9912-ace4e6543002';
        $directory = static::getContainer()->get(Dropzone::class)->directory();
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory.'/'.$uuid, 'kept');

        $shown = $this->answer('/ux/dropzone/'.$data.'/'.$uuid, $session);
        $this->assertSame([200, 'kept'], [$shown->getStatusCode(), $shown->getContent()]);

        $removed = $this->answer('/ux/dropzone/'.$data.'/'.$uuid.'/delete', $session);
        $this->assertSame(200, $removed->getStatusCode());
        $this->assertFileDoesNotExist($directory.'/'.$uuid);
    }

    /** What a drop zone of that visitor's page hands its address: its settings and the visitor's token. */
    private function data(Session $session): string
    {
        $page = Request::create('https://localhost/');
        $page->setSession($session);
        $requests = static::getContainer()->get('request_stack');
        $requests->push($page);
        try {
            return static::getContainer()->get(Dropzone::class)->data([]);
        } finally {
            $requests->pop();
        }
    }

    private function answer(string $address, Session $session): Response
    {
        $request = Request::create('https://localhost'.$address, 'POST');
        $request->setSession($session);

        return static::getContainer()->get('http_kernel')->handle($request);
    }
}
