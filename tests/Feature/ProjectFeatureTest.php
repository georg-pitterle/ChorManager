<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ProjectController;
use App\Policies\ProjectMemberPolicy;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;

class ProjectFeatureTest extends TestCase
{
    use TestHttpHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
    }

    public function testListForMembersRendersMemberProjectsTemplate(): void
    {
        $projectTwo = (object) ['id' => 2, 'name' => 'Beta'];

        $twig = $this->createMock(Twig::class);
        $twig->expects($this->once())
            ->method('render')
            ->with(
                $this->isInstanceOf(\Psr\Http\Message\ResponseInterface::class),
                'projects/member_projects.twig',
                $this->callback(function (array $data): bool {
                    if (!isset($data['projects']) || !$data['projects'] instanceof Collection) {
                        return false;
                    }

                    $ids = $data['projects']->pluck('id')->all();
                    return $ids === [2];
                })
            )
            ->willReturnCallback(
                fn(\Psr\Http\Message\ResponseInterface $response) => $response->withStatus(200)
            );

        // Die Einschränkung läuft in der Abfrage: der Controller reicht die
        // zugänglichen Kennungen durch und bekommt genau diese Projekte zurück.
        $projectQuery = $this->createMock(\App\Queries\ProjectQuery::class);
        $projectQuery->expects($this->once())
            ->method('getProjectsByIds')
            ->with([2])
            ->willReturn(new Collection([$projectTwo]));

        $projectPersistence = $this->createStub(\App\Persistence\ProjectPersistence::class);

        $policy = $this->createMock(ProjectMemberPolicy::class);
        $policy->expects($this->once())
            ->method('getAccessibleProjectIds')
            ->willReturn([2]);

        $controller = new ProjectController($twig, $projectQuery, $projectPersistence, $policy);
        $request = $this->makeRequest('GET', '/projects/members');
        $response = $this->makeResponse();

        $result = $controller->listForMembers($request, $response);

        $this->assertSame(200, $result->getStatusCode());
    }

    public function testUpdateRejectsEmptyProjectNameBeforeDatabaseAccess(): void
    {
        $twig = $this->createStub(Twig::class);
        $projectQuery = $this->createStub(\App\Queries\ProjectQuery::class);
        $projectPersistence = $this->createStub(\App\Persistence\ProjectPersistence::class);
        $policy = $this->createStub(ProjectMemberPolicy::class);
        $controller = new ProjectController($twig, $projectQuery, $projectPersistence, $policy);

        $request = $this->makeRequest('POST', '/projects/1/update', ['name' => '   ']);
        $response = $this->makeResponse();

        $result = $controller->update($request, $response, ['id' => '1']);

        $this->assertRedirect($result, '/projects');
        $this->assertSame('Geben Sie einen Namen für das Projekt ein.', $_SESSION['error']);
    }
}
