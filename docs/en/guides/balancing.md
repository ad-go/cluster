# Balancing visitors

The gateway decides where a request is **executed**. Balancing decides which node the
visitor **comes to**, so that the nodes share the work and a node that is down is avoided.

```
cluster.balance = true
```

!!! warning
    Visitors then see the address of a node (`n2.example.com`), not the common one.
    The feature has only been tried locally, with Chromium.

## How it works

1. On the first page the browser is sent to a start page (`cluster/balance/start`).
2. The page measures every node from the browser (`cluster/balance/ping`) and goes to
   the one with the lowest time: the network as the visitor sees it, plus the load the
   node reports. The choice is remembered; it does not jump between nodes for small differences.
3. A service worker (`cluster/balance/worker`) keeps the start page in the browser. If
   the node stops answering, the page opens from the browser and takes the visitor to another node.
4. A node that is busy (average time above `balanceBusyMs`) or unhealthy sends page loads
   to a better node itself, at most once per visit.

Only page loads made by a person in a browser are moved. Forms, AJAX and API requests,
robots and requests passed on by another node are left alone.

## What to prepare

- Put the public pages in `cluster.localPaths`; otherwise every node passes the request
  on to the primary and balancing gains nothing.
- Logged-in users are not moved by the server while `balanceSharedCookies = false`. If the
  session is valid on all nodes (`Config\Cookie::$domain = '.example.com'`), set
  `cluster.balanceSharedCookies = true`.
- The texts of the start page are in `Language/{en,ro}/Cluster.php`, and the page can be
  replaced through `Config\Cluster::$views['balance']`.

## Turning it off

`cluster.balance = false`. The routes then answer 404, and the service worker left in
browsers no longer finds the start page and lets requests through.

## Limits

- On a first visit, if the node DNS points at is down, the start page cannot load. The
  page kept in the browser only helps visitors who have been there before.
- The service worker exists only on the addresses through which the visitor passed the
  start page.
