<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\Names;
use ContractRegister\Store\ObjectType;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ChooseEmployeeAction
{
    public function __construct(private Names $names) {}

    #[Route('/employee', name: 'choose_employee', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $id = $request->request->getString('employee');
        $name = $this->names->of(ObjectType::Employee, [$id])[$id] ?? throw new BadRequestHttpException('There is no such employee.');
        $back = $request->request->getString('back');
        // An address that begins with two slashes is another site.
        $response = new RedirectResponse(preg_match('~^/(?![/\\\\])[\x21-\x7e]*$~D', $back) === 1 ? $back : '/', Response::HTTP_SEE_OTHER);
        $response->headers->setCookie(Cookie::create(Writer::COOKIE, $id));
        $response->headers->setCookie(Cookie::create('employee_name', $name));

        return $response;
    }
}
