#!/usr/bin/env node
/**
 * Reverb 多节点同步验证（零依赖，Node 22 原生 WebSocket + fetch）
 *
 * ── 要证明的那条路径 ──
 *
 *   客户端连【节点 B :6002】订阅 private-live-room.1
 *        ↓
 *   POST /api/v1/live-rooms/1/barrages（应用广播走 .env 的 REVERB_HOST=reverb，
 *                                     也就是【节点 A】）
 *        ↓
 *   节点 A 发到 Redis 频道 'reverb'（scaling.enabled=true 时）
 *        ↓
 *   节点 B subscribe 收到 → 推给它持有的 WebSocket 连接
 *
 * 只有开启 scaling 时节点 B 才收得到。所以关掉 scaling 重跑同一脚本
 * 应「收不到」—— 这个对照比单看收到更有说服力。
 *
 * ── 为什么不用 playwright / pusher-js ──
 *
 * 宿主机没有可用的 playwright-core / pusher-js 包，且浏览器会引入
 * 渲染与调度噪声。Pusher 的 WebSocket 协议帧很简单，用 Node 22 原生的
 * WebSocket 手写几十行就能精确控制每一步，失败时也能定位到具体是哪一帧。
 *
 * 用法：
 *   node scripts/verify-reverb-scaling.js                  # 期望收到（默认）
 *   node scripts/verify-reverb-scaling.js --expect=none    # 期望收不到（对照）
 *   node scripts/verify-reverb-scaling.js --port=6002      # 指定节点 B 端口
 *
 * 退出码：0 = 符合预期，1 = 不符合预期或出错。
 */

const fs = require('node:fs');
const path = require('node:path');

// ── 配置 ──
const args = process.argv.slice(2);
const expect = (args.find((a) => a.startsWith('--expect=')) || '--expect=receive').split('=')[1];
const port = parseInt((args.find((a) => a.startsWith('--port=')) || '--port=6002').split('=')[1], 10);
const APP_BASE = 'http://localhost:8081';
const ROOM_ID = 1;
const USER_ID = 1;
const TIMEOUT_MS = 12000;

// key 从 src/.env 读（.env 被 gitignore），绝不硬编码进版本控制。
const envPath = path.resolve(__dirname, '../src/.env');
const appKey = fs.readFileSync(envPath, 'utf8').match(/^REVERB_APP_KEY=(.*)$/m)?.[1]?.trim();
if (!appKey) {
  console.error('✗ 无法从 src/.env 读取 REVERB_APP_KEY');
  process.exit(1);
}

const channel = `private-live-room.${ROOM_ID}`;
const marker = `scaling-probe-${Date.now()}`;
const stages = [];

function stage(msg) {
  stages.push(msg);
  console.log('  ' + msg);
}

function fail(msg) {
  console.error('\n✗ ' + msg);
  console.error('  已完成步骤：\n    ' + stages.join('\n    '));
  process.exit(1);
}

function pass(msg) {
  console.log('\n✓ ' + msg);
  process.exit(0);
}

const timer = setTimeout(() => fail(`超时 ${TIMEOUT_MS}ms（期望=${expect}）`), TIMEOUT_MS);

let socketId = null;
let subscribed = false;
let sent = false;
let received = false;

const ws = new WebSocket(
  `ws://localhost:${port}/app/${appKey}?protocol=7&client=js&version=8.4.0&flash=false`,
);

function send(event, data) {
  ws.send(JSON.stringify({ event, data }));
}

ws.addEventListener('error', () => {
  clearTimeout(timer);
  fail(`WebSocket 连不上 :${port}（节点 B 是否启动？）`);
});

ws.addEventListener('message', async (ev) => {
  let msg;
  try {
    msg = JSON.parse(ev.data);
  } catch {
    return;
  }

  // ① 连接建立 → 拿 socket_id
  if (msg.event === 'pusher:connection_established') {
    const info = typeof msg.data === 'string' ? JSON.parse(msg.data) : msg.data;
    socketId = info.socket_id;
    stage(`连接节点 B(:${port}) 成功，socket_id=${socketId}`);

    // ② 私有频道鉴权：走 nginx → app 的 /broadcasting/auth。
    //    必须 form-urlencoded 且带 X-User-Id，否则后端读不到参数/身份。
    const body = new URLSearchParams({ socket_id: socketId, channel_name: channel });
    const res = await fetch(`${APP_BASE}/broadcasting/auth`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
        'X-User-Id': String(USER_ID),
      },
      body,
    });
    const auth = await res.json();
    if (!res.ok || !auth.auth) {
      clearTimeout(timer);
      fail(`频道鉴权失败 status=${res.status} body=${JSON.stringify(auth)}`);
    }
    stage(`私有频道鉴权通过`);

    send('pusher:subscribe', { channel, auth: auth.auth });
    return;
  }

  // ③ 订阅成功 → 触发一次广播（从应用侧，广播目标是节点 A）
  if (msg.event === 'pusher_internal:subscription_succeeded' && !subscribed) {
    subscribed = true;
    stage(`订阅 ${channel} 成功，发送探针弹幕（广播经应用→节点A）`);

    const res = await fetch(`${APP_BASE}/api/v1/live-rooms/${ROOM_ID}/barrages`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-User-Id': String(USER_ID),
      },
      body: JSON.stringify({ content: marker }),
    });
    const payload = await res.text();
    if (!res.ok) {
      clearTimeout(timer);
      fail(`发弹幕失败 status=${res.status} body=${payload}`);
    }
    sent = true;
    stage(`弹幕已受理（HTTP ${res.status}），等待节点 B 回推…`);

    // 对照模式：发完就等超时，不应收到
    if (expect === 'none') {
      setTimeout(() => {
        clearTimeout(timer);
        if (received) {
          fail('关掉 scaling 后节点 B 仍收到消息，对照实验无效');
        }
        pass('对照成立：未开启 scaling 时，节点 B 收不到经节点 A 发出的广播');
      }, 3000);
    }
    return;
  }

  // ④ 收到广播
  if (msg.event === 'barrage.sent') {
    const data = typeof msg.data === 'string' ? JSON.parse(msg.data) : msg.data;
    if (data.content !== marker) {
      return; // 别人的弹幕（压测残留等），忽略
    }
    received = true;
    clearTimeout(timer);
    stage(`节点 B 收到 barrage.sent，message_id=${data.message_id}`);

    if (expect === 'none') {
      fail('期望收不到，却收到了（scaling 是否真的关掉了？）');
    }
    pass('跨节点同步成立：广播由节点 A 发出，经 Redis 同步到节点 B 的客户端');
  }

  if (msg.event === 'pusher:error') {
    clearTimeout(timer);
    fail(`Reverb 返回错误：${JSON.stringify(msg.data)}`);
  }
});

process.on('exit', () => {
  try { ws.close(); } catch { /* 已关闭 */ }
});
