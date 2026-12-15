<?php

declare(strict_types=1);

namespace OCA\StarRate\Tests\Unit\Controller;

use OCA\StarRate\Controller\ShareController;
use OCA\StarRate\Service\ShareService;
use OCA\StarRate\Service\TagService;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Der Gastname kommt vom Browser. Hat der Besitzer am Link einen Namen hinterlegt,
 * muss der gelten — sonst könnte ein Hand-Request z. B. den Besitzernamen setzen.
 */
class ShareControllerGuestNameTest extends TestCase
{
    private const TOKEN = 'tok123';

    /** @var IRequest&MockObject */
    private IRequest $request;
    /** @var ShareService&MockObject */
    private ShareService $shareService;
    private ShareController $controller;

    protected function setUp(): void
    {
        $this->request      = $this->createMock(IRequest::class);
        $this->shareService = $this->createMock(ShareService::class);
        $this->shareService->method('isShareValid')->willReturn(true);
        $this->shareService->method('fileExistsInShare')->willReturn(true);

        $this->controller = new ShareController(
            'starrate',
            $this->request,
            $this->shareService,
            $this->createMock(TagService::class),
            $this->createMock(IUserSession::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(IConfig::class),
            $this->createMock(ISession::class),
        );
    }

    private function givenShare(array $overrides = []): void
    {
        $this->shareService->method('getShare')->willReturn(array_merge([
            'token'         => self::TOKEN,
            'owner_id'      => 'owner',
            'nc_path'       => '/Fotos',
            'permissions'   => ShareService::PERM_RATE,
            'allow_comment' => true,
        ], $overrides));
    }

    private function givenBody(array $body): void
    {
        $this->request->method('getParams')->willReturn($body);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}> */
    public static function nameCases(): array
    {
        return [
            'hinterlegter Name schlägt Request'  => [['guest_name' => 'Anna'], ['guest_name' => 'Merlin'], 'Anna'],
            'hinterlegter Name, Request leer'    => [['guest_name' => 'Anna'], [], 'Anna'],
            'ohne hinterlegten Namen: Request'   => [['guest_name' => ''], ['guest_name' => ' Bob '], 'Bob'],
        ];
    }

    /** @dataProvider nameCases */
    public function testGuestRateUsesStoredGuestName(array $share, array $body, string $expected): void
    {
        $this->givenShare($share);
        $this->givenBody(['file_id' => 7, 'rating' => 3] + $body);

        $this->shareService->expects($this->once())
            ->method('saveGuestRating')
            ->with($this->anything(), 7, 3, null, null, $expected)
            ->willReturn(['file_id' => 7]);

        $this->assertSame(Http::STATUS_OK, $this->controller->guestRate(self::TOKEN)->getStatus());
    }

    public function testGuestRateFallsBackToGastWithoutAnyName(): void
    {
        $this->givenShare(['guest_name' => '']);
        $this->givenBody(['file_id' => 7, 'rating' => 3, 'guest_name' => '  ']);

        $this->shareService->expects($this->once())
            ->method('saveGuestRating')
            ->with($this->anything(), 7, 3, null, null, 'Gast')
            ->willReturn(['file_id' => 7]);

        $this->controller->guestRate(self::TOKEN);
    }

    /** @dataProvider nameCases */
    public function testGuestCommentUsesStoredGuestName(array $share, array $body, string $expected): void
    {
        $this->givenShare($share);
        $this->givenBody(['file_id' => 7, 'comment' => 'Nice'] + $body);

        $this->shareService->expects($this->once())
            ->method('saveComment')
            ->with(7, 'Nice', 'guest', $expected)
            ->willReturn(['file_id' => 7, 'comment' => 'Nice', 'author_type' => 'guest', 'author_name' => $expected, 'updated_at' => 1]);
        $this->shareService->expects($this->once())
            ->method('appendCommentToLog')
            ->with($this->anything(), 7, 'Nice', $expected);

        $this->assertSame(Http::STATUS_OK, $this->controller->guestSaveComment(self::TOKEN)->getStatus());
    }
}
