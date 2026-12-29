<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\Controller;

use Catlyn\DataImportBundle\Security\AccessGuard;
use Catlyn\DataImportBundle\Security\CsrfGuard;
use Catlyn\DataImportBundle\Source\SourceLocator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The Data Import screen, opened in a tab of the classic admin (?embed=1) or on its own. */
final class AppController extends AbstractController
{
    public function __construct(private readonly AccessGuard $access, private readonly CsrfGuard $csrf, private readonly SourceLocator $sources)
    {
    }

    #[Route('', name: 'catlyn_data_import_app', methods: ['GET'])]
    public function page(Request $request): Response
    {
        $user = $this->access->requireView($request);
        $response = $this->render('@CatlynDataImport/app.html.twig', [
            'embed' => $request->query->getBoolean('embed'),
            'csrf' => $this->csrf->token(),
            'adminCsrf' => $this->csrf->adminToken($request),
            'apiBase' => rtrim($this->generateUrl('catlyn_data_import_app'), '/').'/api',
            'canManage' => AccessGuard::canManage($user),
            'sourceDirs' => AccessGuard::canManage($user) ? $this->sources->serverFolders() : [],
            'userName' => $user->getName(),
            'openTemplate' => $request->query->getInt('template') ?: null,
        ]);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
