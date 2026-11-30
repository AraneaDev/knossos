<?php

declare(strict_types=1);

namespace Knossos\Classification;

/** Infers roles from Django, FastAPI, Flask, and Celery conventions. */
final readonly class PythonFrameworkRoleRule extends AbstractFrameworkRoleRule
{
    use CertainConfidence;

    /** {@inheritDoc} */
    public function id(): string
    {
        return 'python.framework.ast.v1';
    }

    /** {@inheritDoc} */
    protected function knownRoles(): array
    {
        return [
            'django.middleware',
            'django.model',
            'django.view',
            'fastapi.route_handler',
            'flask.route_handler',
            'flask.view',
            'python.task',
        ];
    }

    /** {@inheritDoc} */
    protected function attributeKey(): string
    {
        return 'python_framework_roles';
    }

    /** {@inheritDoc} */
    protected function evidenceMeta(): array
    {
        return ['source' => 'python AST decorator/base'];
    }
}
