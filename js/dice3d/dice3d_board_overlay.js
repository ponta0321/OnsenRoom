// 3D ダイスオーバーレイ管理
//
// overlay は document.body 直下に position:fixed で配置する。
// ボードやセルマップのスクロール/範囲に制約されず、画面全体の最前面に表示される。
// pointer-events:none により下の UI (コマ操作・チャット等) のクリック操作は完全素通り。
//
// 公開 API:
//   initBoardOverlay(parentElOrNull, options) : 初期化
//     parentEl は後方互換用に受けるが、実際の mount 先は document.body。
//   playRoll(spec, totalValue, options) : ダイスロールを再生
//   clearDice()                          : 全ダイス即時消去
//   setBoardSize()                       : (互換用、resize を再計算するだけ)
//
// spec: [{ die: 'd6', value: 4 }, ...]
// totalValue: 合計値 (停止後に表示する数値、BCDice の +X 計算込み)

import * as THREE from 'three';
import * as CANNON from 'cannon-es';
import {
  THREE as _THREE,
  loadPresets,
  loadDie,
  createWorld,
  spawnDie,
  pickPreset,
  getPhysParams,
  isSettled,
  verifyResult,
  isSupportedSurface,
  surfaceToDieKey,
  isWebGLSupported,
  DICE_FACE_COUNT,
  SETTLE_SUSTAIN_MS,
  MIN_ROLL_MS,
  MAX_ROLL_MS,
} from './dice3d_core.js';
import { getSettings } from './dice3d_settings.js';

// レイヤー (重なり回避) のオフセット範囲
const LAYER_OFFSET_RANGE = 0.5;

// -------------------------------------------------------- material 調整 (opacity + emissive)
// mesh の全 material を clone し、opacity / transparent / emissive を設定する。
// - opacity: 透過度 (NaN/不正は 1 にフォールバック)
// - emissive: 底上げ照度 (map の色を暗面でも見える程度に底上げ、特に平面的な d2_coin 対策)
// MeshStandardMaterial / MeshPhysicalMaterial は emissive + emissiveMap を持つ。
// MeshBasicMaterial (ライト無視) の場合は emissive が無いので何もしない。
function applyMaterialAdjustments(root, opacity, die) {
  let op = typeof opacity === 'number' && !isNaN(opacity) ? opacity : 1;
  op = Math.max(0, Math.min(1, op));
  // d2_coin は平面的で normalMap の立体感も弱いため emissive を強め、
  // 他のダイスは控えめに入れて暗面最低照度だけ底上げ。
  const emissiveLevel = (die === 'd2_coin') ? 0.35 : 0.15;
  root.traverse((obj) => {
    if (!obj.isMesh || !obj.material) return;
    const mats = Array.isArray(obj.material) ? obj.material : [obj.material];
    const cloned = mats.map((m) => {
      const nm = m.clone();
      nm.transparent = op < 1;
      nm.opacity = op;
      // emissive が定義されている material (MeshStandard/Physical 等) のみ適用
      if (nm.emissive && typeof nm.emissive.setScalar === 'function') {
        nm.emissive.setScalar(emissiveLevel);
        // 色テクスチャがあれば emissiveMap として同じテクスチャを流用
        // (地色が emissive として発光するので、テクスチャの数字も一緒に底上げされる)
        if (nm.map && !nm.emissiveMap) {
          nm.emissiveMap = nm.map;
        }
      }
      nm.needsUpdate = true;
      return nm;
    });
    obj.material = Array.isArray(obj.material) ? cloned : cloned[0];
  });
}

// 冪等性キャッシュ: 同じロール XML を複数回受信した時に 1 回しか演出しない
const recentlyPlayed = new Map(); // key -> timestamp
const RECENTLY_PLAYED_TTL_MS = 30 * 1000;

let renderer = null;
let scene = null;
let camera = null;
let containerEl = null;
let canvasEl = null;
let resultBubbleEl = null;
let animating = false;
let activeDice = [];
let lastTick = 0;
let currentRollKey = null;      // 現在再生中のロールの冪等性キー
let settledCallback = null;      // 全ダイス停止時のコールバック
let rollSettledFired = false;    // 現ロールの settled コールバック発火済みフラグ
let initFailed = false;          // 初期化 (WebGL 非対応・preset ロード失敗等) で機能無効化

// 全ダイス停止 (3D アニメが停止姿勢に到達) した時のコールバックを登録する
// cb(key) の形で呼ばれる (key は playRoll({ key }) の値)
export function onRollSettled(cb) {
  settledCallback = cb;
}

// -------------------------------------------------------- 初期化
// parentEl は後方互換引数 (無視)。実際の mount 先は document.body。
// WebGL 非対応ブラウザや preset/GLB ロード失敗時は initFailed=true になり、
// 以後 playRoll は何もしない (従来の 2D ダイス表示のみで動作する)。
export async function initBoardOverlay(parentEl, options = {}) {
  if (renderer) return; // 二重初期化防止
  if (initFailed) return; // 一度失敗したら再試行しない

  // WebGL サポート検出 (非対応なら 3D は無効、2D のみで動作)
  if (!isWebGLSupported()) {
    console.info('[dice3d] WebGL not supported, 3D overlay disabled (2D fallback only)');
    initFailed = true;
    return;
  }

  // container を body 直下に配置、viewport 全体、操作素通り。
  // z-index: ボード (1〜3) より上、UI 要素 (trashbox z=99, ダイスウィンドウ, 設定等) より下にする。
  // 50 ならボード上に見えるが UI (trashbox 等) は 3D オーバーレイより前面で正常表示される。
  containerEl = document.createElement('div');
  containerEl.id = 'dice3d_overlay';
  containerEl.style.cssText = `
    position: fixed; left: 0; top: 0; width: 100vw; height: 100vh;
    pointer-events: none; z-index: 50;
    overflow: visible;
  `;

  canvasEl = document.createElement('canvas');
  canvasEl.style.cssText = `display: block; width: 100%; height: 100%;`;
  containerEl.appendChild(canvasEl);

  resultBubbleEl = document.createElement('div');
  resultBubbleEl.id = 'dice3d_result_bubble';
  resultBubbleEl.style.cssText = `
    position: absolute; left: 50%; bottom: 40px; transform: translateX(-50%);
    background: rgba(0,0,0,0.7); color: #fff; padding: 10px 24px;
    border-radius: 28px; font-size: 28px; font-weight: bold;
    min-width: 60px; text-align: center; font-family: sans-serif;
    opacity: 0; transition: opacity 0.3s;
    text-shadow: 0 1px 2px rgba(0,0,0,0.5);
  `;
  containerEl.appendChild(resultBubbleEl);

  document.body.appendChild(containerEl);

  // three.js セットアップ
  renderer = new THREE.WebGLRenderer({ canvas: canvasEl, antialias: true, alpha: true });
  renderer.setPixelRatio(window.devicePixelRatio);

  scene = new THREE.Scene();

  // カメラ: 真上寄りから見下ろし、少し引いて壁 (±2.0) が画面内に余裕を持って収まるように
  camera = new THREE.PerspectiveCamera(35, 1, 0.1, 100);
  camera.position.set(0, 8.0, 1.6);
  camera.lookAt(0, 0, 0);

  // 照明: 全方向から光を当てて、normalMap による暗面を解消する。
  // AmbientLight だけだと normalMap の陰影が出ないのでダイスが平面のように見える。
  // 6 面体ライトケージ (±X, ±Y, ±Z) + 強めの AmbientLight で立体感も維持しつつ暗面を消す。
  scene.add(new THREE.AmbientLight(0xffffff, 1.5));
  const lightPositions = [
    [ 10, 10, 10], [-10, 10, 10], [ 10, 10,-10], [-10, 10,-10],
    [ 10,-10, 10], [-10,-10, 10], [ 10,-10,-10], [-10,-10,-10],
  ];
  for (const p of lightPositions) {
    const l = new THREE.PointLight(0xffffff, 0.6, 0, 0); // distance=0 で減衰なし、decay=0 で完全フラット
    l.position.set(p[0], p[1], p[2]);
    scene.add(l);
  }

  // preset を先読み (失敗時は initFailed=true で 3D を無効化、2D のみで動作)
  try {
    await loadPresets(options.presetsUrl);
  } catch (err) {
    console.warn('[dice3d] preset load failed, 3D overlay disabled:', err);
    initFailed = true;
    // DOM は作ってしまったので掃除
    if (containerEl && containerEl.parentNode) {
      containerEl.parentNode.removeChild(containerEl);
    }
    containerEl = null;
    canvasEl = null;
    renderer = null;
    return;
  }

  resize();
  window.addEventListener('resize', resize);
}

function resize() {
  if (!renderer) return;
  const w = window.innerWidth;
  const h = window.innerHeight;
  if (w <= 0 || h <= 0) return;
  renderer.setSize(w, h, false);
  camera.aspect = w / h;
  camera.updateProjectionMatrix();
}

// 後方互換 API: 以前は boardsurface のリサイズ時に呼ぶ想定だったが、
// viewport 固定になったので resize() を呼ぶだけ (window resize でも呼ばれる)。
export function setBoardSize() {
  resize();
}

// -------------------------------------------------------- ダイス消去
export function clearDice() {
  for (const d of activeDice) {
    scene.remove(d.layer);
  }
  activeDice = [];
  if (resultBubbleEl) resultBubbleEl.style.opacity = '0';
}

// -------------------------------------------------------- ロール再生
// spec: [{ die, value }, ...]
// totalValue: 合計値 (BCDice の計算込み)
// options.key: 冪等性キー (省略時はキャッシュしない)
export async function playRoll(spec, totalValue, options = {}) {
  if (initFailed) {
    // WebGL 非対応・preset ロード失敗等で無効化されている (2D のみで動作)
    return;
  }
  if (!renderer) {
    console.warn('[dice3d] playRoll called before initBoardOverlay');
    return;
  }
  const settings = getSettings();
  console.debug('[dice3d] playRoll', { specLen: spec.length, totalValue, key: options.key, settings });
  if (!settings.boardEnabled) {
    console.debug('[dice3d] skipped: boardEnabled=false');
    return;
  }

  // 冪等性チェック
  if (options.key) {
    pruneRecentlyPlayed();
    if (recentlyPlayed.has(options.key)) return;
    recentlyPlayed.set(options.key, performance.now());
  }

  clearDice();
  currentRollKey = options.key || null;
  rollSettledFired = false;

  // SP (画面幅狭い) の時はダイス数上限で間引く
  // 上限超過時は 3D をスキップし、2D 画像のみで表示される
  const isNarrow = window.innerWidth < 768;
  if (isNarrow && spec.length > (settings.maxDiceOnSp || 5)) {
    console.info('[dice3d] SP dice count exceeded (' + spec.length + ' > ' + settings.maxDiceOnSp + '), skipping 3D render');
    return;
  }

  // 対応ダイスだけに絞る
  const filtered = spec.filter(s => DICE_FACE_COUNT[s.die]);
  if (filtered.length === 0) return;

  // GLB + ConvexPolyhedron をロード
  const unique = [...new Set(filtered.map(s => s.die))];
  try {
    await Promise.all(unique.map(die => loadDie(die, options.glbBase)));
  } catch (err) {
    console.warn('[dice3d] GLB load failed', err);
    return;
  }

  // 各ダイスを独立ワールド + レイヤーで投入
  for (let i = 0; i < filtered.length; i++) {
    const { die, value } = filtered[i];
    const maxV = DICE_FACE_COUNT[die];
    if (value < 1 || value > maxV) continue;

    const preset = pickPreset(die, value);
    if (!preset) continue;

    const ctx = createWorld();
    const body = spawnDie(ctx, (await loadDie(die)).shape, preset);

    const layer = new THREE.Group();
    layer.rotation.y = Math.random() * Math.PI * 2;
    layer.position.x = (Math.random() * 2 - 1) * LAYER_OFFSET_RANGE;
    layer.position.z = (Math.random() * 2 - 1) * LAYER_OFFSET_RANGE;
    scene.add(layer);

    const entry = await loadDie(die);
    const mesh = entry.template.clone(true);
    mesh.scale.setScalar(getPhysParams().dieSize);
    applyMaterialAdjustments(mesh, settings.opacity, die);
    layer.add(mesh);

    activeDice.push({
      mesh, body, world: ctx.world, layer,
      die, value,
      phase: 'rolling',
      rollStartTime: performance.now(),
      settleStableSince: 0,
      heldUntil: 0,
    });
  }

  // 停止時に表示する数値 (BCDice 計算込みの合計)
  resultBubbleEl.dataset.totalValue = String(totalValue != null
    ? totalValue
    : filtered.reduce((a, b) => a + b.value, 0));

  resultBubbleEl.style.opacity = '0';
  startAnimation();
}

// -------------------------------------------------------- 冪等性キャッシュ掃除
function pruneRecentlyPlayed() {
  const now = performance.now();
  for (const [key, ts] of recentlyPlayed) {
    if (now - ts > RECENTLY_PLAYED_TTL_MS) recentlyPlayed.delete(key);
  }
}

// -------------------------------------------------------- アニメループ
function startAnimation() {
  if (animating) return;
  animating = true;
  lastTick = performance.now();
  requestAnimationFrame(animate);
}

function stopAnimation() {
  animating = false;
}

function animate(now) {
  if (!animating) return;
  requestAnimationFrame(animate);

  // 独立ワールドそれぞれを step (1 フレーム 2 ステップ = 120Hz 相当)
  for (const d of activeDice) {
    for (let i = 0; i < 2; i++) d.world.step(1 / 120);
  }

  const settings = getSettings();
  const holdMs = settings.holdSeconds * 1000;

  for (const d of activeDice) {
    if (d.phase === 'rolling') {
      const elapsed = now - d.rollStartTime;
      const forced = elapsed > MAX_ROLL_MS;
      const canSettle = elapsed > MIN_ROLL_MS;

      if (canSettle && isSettled(d.body)) {
        if (d.settleStableSince === 0) d.settleStableSince = now;
      } else {
        d.settleStableSince = 0;
      }
      const settled = d.settleStableSince > 0 && (now - d.settleStableSince) > SETTLE_SUSTAIN_MS;

      if (settled || forced) {
        d.body.velocity.set(0, 0, 0);
        d.body.angularVelocity.set(0, 0, 0);
        d.phase = 'held';
        d.heldUntil = now + holdMs;
      }
    }
    d.mesh.position.copy(d.body.position);
    d.mesh.quaternion.copy(d.body.quaternion);
  }

  // 全ダイスが held に入ったら結果吹き出し表示 + settled コールバック発火
  if (activeDice.length > 0
      && activeDice.every(d => d.phase === 'held')
      && resultBubbleEl.style.opacity !== '1') {
    resultBubbleEl.textContent = resultBubbleEl.dataset.totalValue || '';
    resultBubbleEl.style.opacity = '1';
    if (!rollSettledFired && settledCallback) {
      rollSettledFired = true;
      try { settledCallback(currentRollKey); } catch (e) { /* no-op */ }
    }
  }

  // 全ダイスが heldUntil 超過したら消去
  if (activeDice.length > 0 && activeDice.every(d => d.phase === 'held' && now > d.heldUntil)) {
    clearDice();
    stopAnimation();
  }

  renderer.render(scene, camera);
}
