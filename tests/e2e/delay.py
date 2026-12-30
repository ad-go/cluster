# Proxy TCP cu întârziere, pentru bench.sh: python3 delay.py <port> <port_țintă> <secunde>
import asyncio, sys
listen, target, delay = int(sys.argv[1]), int(sys.argv[2]), float(sys.argv[3])

async def pipe(r, w, wait):
    first = True
    while data := await r.read(65536):
        if first and wait:
            await asyncio.sleep(wait)
            first = False
        w.write(data)
        await w.drain()
    w.close()

async def handle(r, w):
    tr, tw = await asyncio.open_connection('127.0.0.1', target)
    await asyncio.gather(pipe(r, tw, delay), pipe(tr, w, 0), return_exceptions=True)

async def main():
    async with await asyncio.start_server(handle, '127.0.0.1', listen) as s:
        await s.serve_forever()

asyncio.run(main())
