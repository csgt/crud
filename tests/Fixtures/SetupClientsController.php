<?php
namespace Csgt\Crud\Tests\Fixtures;

use Csgt\Crud\CrudController;
use Illuminate\Http\Request;

/**
 * Declares its fields in setup(), as an application controller does, and exposes
 * an action that runs it the way index(), data() and the others do.
 */
class SetupClientsController extends CrudController
{
    public function setup(Request $request)
    {
        $this->setModel(new Client);
        $this->setField(['field' => 'name', 'name' => 'Name']);
        $this->setField(['field' => 'secret', 'name' => 'Secret', 'show' => false, 'editable' => true]);
        $this->setExtraButton(['url' => '/x']);
        $this->setWhere('name', 'x');
        $this->setQueryScope(function ($query) {
            $query->where('name', '!=', 'y');
        });
    }

    public function action(Request $request)
    {
        $this->setup($request);
    }
}
