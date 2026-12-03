<?php

namespace Exceedone\Exment\Services\FileServer\Dav;

use Exceedone\Exment\Model\FileWorkspace;
use Sabre\DAV\Collection;
use Sabre\DAV\Exception\NotFound;

/**
 * The top of the WebDAV tree (ISS02981): a folder for each workspace the user may see. Two
 * workspaces of the same name are told apart by their id ("Name (12)").
 */
class DavRoot extends Collection
{
    /** @var array<string, FileWorkspace>|null */
    protected ?array $workspaces = null;

    public function __construct(protected DavContext $context)
    {
    }

    public function getName()
    {
        return '';
    }

    /**
     * @return array<string, FileWorkspace> the name in WebDAV => the workspace
     */
    protected function workspaces(): array
    {
        if (!isset($this->workspaces)) {
            $all = $this->context->library->access()->workspaces();
            $counts = $all->countBy(fn (FileWorkspace $workspace) => DavNames::safe($workspace->name));
            $this->workspaces = [];
            foreach ($all as $workspace) {
                $name = DavNames::safe($workspace->name);
                if (($counts[$name] ?? 0) > 1) {
                    $name .= ' (' . $workspace->id . ')';
                }
                $this->workspaces[$name] = $workspace;
            }
        }
        return $this->workspaces;
    }

    public function getChildren()
    {
        $children = [];
        foreach ($this->workspaces() as $name => $workspace) {
            $children[] = new DavFolder($this->context, $workspace, null, $name);
        }
        return $children;
    }

    public function getChild($name)
    {
        $workspace = $this->workspaces()[$name] ?? null;
        if (!isset($workspace)) {
            throw new NotFound();
        }
        return new DavFolder($this->context, $workspace, null, $name);
    }

    public function childExists($name)
    {
        return array_key_exists($name, $this->workspaces());
    }
}
