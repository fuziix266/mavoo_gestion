<?php

declare(strict_types=1);

namespace Ligas\Controller;

use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;

class IndexController extends AbstractActionController
{
    public function indexAction(): Response
    {
        $deporte = (string) $this->params()->fromRoute('deporte', 'padel');

        return $this->redirect()->toRoute('ligas.ajustes', ['deporte' => $deporte]);
    }
}
