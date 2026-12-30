<!doctype html>
<meta charset="utf-8">
<meta name="robots" content="noindex">
<title>Cluster</title>
<h1>Cluster</h1>
<pre><?= esc($message) ?></pre>
<form method="post" action="" autocomplete="off">
    <?= csrf_field() ?>
    <p><?= lang('Cluster.key') ?> <input type="password" name="key" size="50"></p>
    <p><?= lang('Cluster.admin') ?> <input type="email" name="email"> <input type="password" name="password"></p>
    <p><?= lang('Cluster.node') ?> <input type="text" name="node" size="20"></p>
    <p>localPaths <input type="text" name="localPaths" size="50" placeholder="/, products*"></p>
    <?php foreach ($actions as $action) : ?>
        <p><button name="action" value="<?= esc($action, 'attr') ?>"><?= lang('Cluster.action.' . $action) ?></button></p>
    <?php endforeach ?>
</form>
