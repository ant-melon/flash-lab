/**
 * 弹幕端到端延迟验证脚本（阶段3 · 验收标准 <500ms）
 *
 * 用真实 Chrome 打开测试页，走完整的用户路径：
 *   点「连接」→ 等 WebSocket 建立 + 频道订阅成功 → 连发弹幕
 *   → 从页面读回延迟统计 → 判定是否达标
 *
 * 为什么不用 curl 验证：
 *   curl 只能测 HTTP 接口，测不到 WebSocket 广播这一段 ——
 *   而弹幕的延迟恰恰主要花在「广播 → 浏览器渲染」上。
 *   必须用真实浏览器才能测出用户感知的端到端延迟。
 */
const { chromium } = require('playwright-core');

const CHROME = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const PAGE_URL = 'http://localhost:8081/barrage-test.html';

(async () => {
  const browser = await chromium.launch({ executablePath: CHROME, headless: true });
  const page = await browser.newPage();

  // 收集页面 console，便于把测试页自己的 log 输出到终端
  const browserLogs = [];
  page.on('console', (m) => browserLogs.push(`[${m.type()}] ${m.text()}`));
  page.on('pageerror', (e) => browserLogs.push(`[pageerror] ${e.message}`));

  console.log('打开测试页…');
  await page.goto(PAGE_URL, { waitUntil: 'domcontentloaded' });

  // ── 点「连接」 ──
  await page.click('#btnConnect');
  console.log('已点击连接，等待 WebSocket 建立与频道订阅…');

  // 等状态灯变绿（on 状态），最多 20 秒。
  // 用 dot.on 作为条件而不是等某个固定时间：连接建立 + 私有频道鉴权
  // 是一次完整的 HTTP 往返，耗时不确定，等固定时长既慢又不可靠。
  //
  // ⚠️ 但 dot.on 只代表 WebSocket 连上了，不代表频道订阅完成 ——
  //    订阅是「连上之后」再发一次鉴权请求、等 Reverb 回执的独立过程。
  //    所以这里要等的是日志里出现「频道订阅成功」，不能用 dot.on 判断。
  await page.waitForFunction(
    () => document.getElementById('log').textContent.includes('频道订阅成功'),
    { timeout: 20000 },
  );

  const statusText = await page.textContent('#statusText');
  console.log('连接状态：', statusText);
  console.log('✓ 私有频道订阅成功');

  // ── 连发 20 条 ──
  console.log('\n连发 20 条弹幕…');
  await page.click('#btnBurst');

  // 等 20 条全部回传：样本数达到 20。
  // 超时给 45 秒 —— 20 条 × 120ms 间隔 = 2.4s 发送时间，
  // 加上每条的端到端延迟，正常情况下 5 秒内就该全部回传。
  // 留这么长的超时是为了容忍浏览器端偶发的一次卡顿，
  // 不要让一次抖动就直接判失败。
  await page.waitForFunction(
    () => {
      const el = document.getElementById('sCount');
      return el && parseInt(el.textContent, 10) >= 20;
    },
    { timeout: 45000 },
  ).catch(async () => {
    const n = await page.textContent('#sCount');
    console.log(`⚠ 超时：只收到 ${n} 个样本（不足 20）`);
  });

  // ── 读回统计 ──
  const stats = await page.evaluate(() => ({
    count: document.getElementById('sCount').textContent,
    avg:   document.getElementById('sAvg').textContent,
    p50:   document.getElementById('sP50').textContent,
    p95:   document.getElementById('sP95').textContent,
    max:   document.getElementById('sMax').textContent,
    verdict: document.getElementById('verdict').textContent,
    verdictClass: document.getElementById('verdict').className,
  }));

  console.log('\n═══ 延迟统计 ═══');
  console.log(`样本数   ${stats.count}`);
  console.log(`平均     ${stats.avg}`);
  console.log(`P50      ${stats.p50}`);
  console.log(`P95      ${stats.p95}`);
  console.log(`最大     ${stats.max}`);
  console.log(`判定     ${stats.verdict}`);

  // ── 顺带验证 XSS 防护：发一条带 HTML 的弹幕，确认它被当纯文本渲染 ──
  console.log('\n验证 XSS 防护（发送含 HTML 标签的内容）…');
  await page.fill('#content', '<img src=x onerror=alert(1)>安全测试');
  await page.click('#btnSend');
  await page.waitForTimeout(2500);

  const xssResult = await page.evaluate(() => {
    const rows = Array.from(document.querySelectorAll('#stream .msg .txt'));
    const hit = rows.find((r) => r.textContent.includes('安全测试'));
    return {
      found: !!hit,
      // 关键判断：内容被当作文本节点处理时，页面里不会有真实的 img 元素
      hasInjectedImg: document.querySelectorAll('#stream img').length > 0,
      rendered: hit ? hit.textContent : null,
    };
  });

  console.log(`  找到该弹幕：${xssResult.found}`);
  console.log(`  内容按纯文本渲染：${xssResult.rendered}`);
  console.log(`  注入出 <img> 元素：${xssResult.hasInjectedImg ? '是（有 XSS 风险！）' : '否 ✓'}`);

  // ── 截图存档 ──
  const shot = '/tmp/barrage-test-result.png';
  await page.screenshot({ path: shot, fullPage: true });
  console.log(`\n截图已保存：${shot}`);

  await browser.close();

  // ── 最终判定 ──
  const pass = stats.verdictClass.includes('pass') && !xssResult.hasInjectedImg;
  console.log(`\n═══ 最终结论：${pass ? '通过 ✓' : '未通过 ✗'} ═══`);
  process.exit(pass ? 0 : 1);
})().catch(async (e) => {
  console.error('验证脚本异常：', e.message);
  process.exit(2);
});
