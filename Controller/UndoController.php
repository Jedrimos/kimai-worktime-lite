<?php

namespace KimaiPlugin\WorkTimeLiteBundle\Controller;

use App\Controller\AbstractController;
use KimaiPlugin\WorkTimeLiteBundle\Service\Trash;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class UndoController extends AbstractController
{
    #[Route(path: '/undo/{id}', name: 'wtl_undo', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function undo(Request $request, int $id, Trash $trash): Response
    {
        if ($this->isCsrfTokenValid('wtl_undo', (string) $request->request->get('_token'))) {
            $trash->restore($this->getUser()->getId(), $id);
            $request->getSession()->remove('wtl_undo');
        }
        $back = (string) $request->request->get('back');

        return $this->redirect(str_starts_with($back, '/') && !str_starts_with($back, '//') ? $back : $this->generateUrl('wtl_today'));
    }
}
