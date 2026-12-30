<?php

namespace App\Controllers;

use CodeIgniter\Shield\Entities\User;

/**
 * Demo pages used by tests/e2e/cluster.sh. NOT for production. Routes:
 *   GET list, me; POST add, adduser, edituser/(:num), deluser/(:num), token/(:num)
 *   GET api (filter "tokens"); GET|POST opt; POST run (sql=..., any statement, through CodeIgniter)
 */
class Web extends \CodeIgniter\Controller
{
    private function node(): string
    {
        return service('cluster')->nodeName();
    }

    public function list()
    {
        $rows = db_connect()->table('products')->orderBy('id')->get()->getResultArray();

        return $this->response->setBody($this->node() . ' ' . implode(',', array_column($rows, 'name')));
    }

    public function add()
    {
        model('ProductModel')->insert(['name' => $this->request->getPost('name'), 'price' => 1]);
        $file = $this->request->getFile('doc');

        return $this->response->setBody($this->node() . ($file ? ' file=' . file_get_contents($file->getTempName()) : ''));
    }

    public function adduser()
    {
        $users = auth()->getProvider();
        $users->save(new User(['username' => $this->request->getPost('name'), 'email' => $this->request->getPost('name') . '@example.com', 'password' => 'Test-only-Pa55-xyz!']));
        $user = $users->findById($users->getInsertID());
        $users->activate($user);
        $user->addGroup('user', 'beta');
        $user->addPermission('users.create');

        return $this->response->setBody($this->node() . ' ' . $user->id);
    }

    public function edituser($id)
    {
        $users = auth()->getProvider();
        $user  = $users->findById((int) $id);
        $user->removeGroup('beta');
        $user->removePermission('users.create');
        $user->email = 'changed@example.com';
        $users->save($user);

        return $this->response->setBody('ok');
    }

    public function deluser($id)
    {
        auth()->getProvider()->delete((int) $id, true);

        return $this->response->setBody('ok');
    }

    public function token($id)
    {
        return $this->response->setBody(auth()->getProvider()->findById((int) $id)->generateAccessToken('t')->raw_token);
    }

    public function api()
    {
        return $this->response->setBody($this->node() . ' ' . auth('tokens')->user()->username);
    }

    public function me()
    {
        return $this->response->setBody($this->node() . ' ' . (auth()->loggedIn() ? auth()->user()->username : 'anon'));
    }

    public function opt()
    {
        if ($this->request->getMethod() === 'POST') {
            setting('App.indexPage', (string) $this->request->getPost('v'));
        }

        return $this->response->setBody($this->node() . ' ' . setting('App.indexPage'));
    }

    public function run()
    {
        db_connect()->query((string) $this->request->getPost('sql'));

        return $this->response->setBody('ok');
    }
}
