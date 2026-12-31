<?php

namespace App\Controller;

use App\Update\ReleaseChecker;
use App\Update\UpdateChannel;
use App\Update\UpdateChannelStore;
use App\Update\UpdatePolicy;
use App\Update\UpdateRunner;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class UpdateController extends AbstractController
{
    #[Route(path: '/admin/update', methods: ['GET'], name: 'admin_update')]
    public function index(): Response
    {
        return $this->render('admin/update.html.twig');
    }

    #[Route(path: '/admin/update/status', methods: ['GET'], name: 'admin_update_status')]
    public function status(Request $request, ReleaseChecker $checker): Response
    {
        return $this->json($checker->status($request->query->getBoolean('refresh'))->toArray());
    }

    #[Route(path: '/admin/update/channel', methods: ['POST'], name: 'admin_update_channel')]
    public function saveChannel(Request $request, UpdateChannelStore $channels): Response
    {
        $this->assertCsrf($request);

        $channel = (string) $request->request->get('channel', '');
        if (!UpdateChannel::isValid($channel)) {
            throw new BadRequestHttpException('Unknown update channel.');
        }

        $channels->save($channel);

        return $this->json(['channel' => $channel]);
    }

    #[Route(path: '/admin/update', methods: ['POST'], name: 'admin_update_run')]
    public function run(Request $request, ReleaseChecker $checker, UpdatePolicy $policy, UpdateRunner $runner, LockFactory $locks): Response
    {
        $this->assertCsrf($request);

        if (!$runner->isAllowed()) {
            throw new BadRequestHttpException('Updates can only run in the prod environment.');
        }

        // A second click, a second tab or a second administrator must not start
        // another Update.sh while one is checking out and installing. Update.sh
        // holds a lock of its own as well, which also covers a run from a shell.
        $lock = $locks->createLock('admin-update', null);
        if (!$lock->acquire()) {
            return $this->json(['error' => 'running'], Response::HTTP_CONFLICT);
        }

        try {
            $status = $checker->status(false);
            $version = $policy->versionToInstall($status);
            $currentVersion = $status->currentVersion;
            $process = $runner->createProcess($version);
        } catch (\Throwable $exception) {
            $lock->release();

            throw $exception;
        }

        $response = new StreamedResponse(function () use ($runner, $process, $version, $currentVersion, $lock): void {
            try {
                $this->prepareStream();
                $runner->stream($process, $currentVersion, $version, function (array $event): void {
                    $this->emitStreamEvent($event);
                });
            } finally {
                $lock->release();
            }
        });

        $response->headers->set('Content-Type', 'application/x-ndjson; charset=utf-8');
        $response->headers->set('Cache-Control', 'no-cache, no-store, must-revalidate');
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    private function assertCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid('admin_update', (string) $request->request->get('token', ''))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    private function prepareStream(): void
    {
        ignore_user_abort(true);
        set_time_limit(0);

        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', 'off');

        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
    }

    private function emitStreamEvent(array $payload): void
    {
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        @ob_flush();
        flush();
    }
}
