// 3D ダイス演出のユーザー設定管理 (localStorage)
//
// 読み書きは getter/setter 経由、デフォルト値は DEFAULTS を使う。

const STORAGE_KEY = 'onsenroom.dice3d.settings.v1';

const DEFAULTS = Object.freeze({
  // ボード上の 3D 演出を有効化する
  boardEnabled: true,
  // ダイスウィンドウ内の 3D 結果面を有効化する (Phase 3)
  windowEnabled: true,
  // 停止後、ダイスが消えるまでの時間 (秒、最低 1)
  holdSeconds: 5,
  // ダイス不透明度 (0.0 = 透明、1.0 = 完全不透明)
  opacity: 1.0,
  // SP 画面でのダイス数上限 (超えたら従来表示にフォールバック)
  maxDiceOnSp: 5,
});

const MIN_HOLD_SECONDS = 1;
const MAX_HOLD_SECONDS = 20;
const MIN_OPACITY = 0.0;
const MAX_OPACITY = 1.0;

function readStorage() {
  try {
    const raw = localStorage.getItem(STORAGE_KEY);
    if (!raw) return {};
    const parsed = JSON.parse(raw);
    return parsed && typeof parsed === 'object' ? parsed : {};
  } catch (err) {
    return {};
  }
}

function writeStorage(obj) {
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(obj));
  } catch (err) {
    // localStorage が使えない場合は無視 (メモリ上の値だけで動く)
  }
}

let cache = { ...DEFAULTS, ...readStorage() };

export function getSettings() {
  return { ...cache };
}

export function setSettings(patch) {
  cache = { ...cache, ...patch };
  // holdSeconds のレンジクランプ
  if (typeof cache.holdSeconds !== 'number' || isNaN(cache.holdSeconds)) {
    cache.holdSeconds = DEFAULTS.holdSeconds;
  }
  cache.holdSeconds = Math.max(MIN_HOLD_SECONDS, Math.min(MAX_HOLD_SECONDS, cache.holdSeconds));
  // opacity のレンジクランプ
  if (typeof cache.opacity !== 'number' || isNaN(cache.opacity)) {
    cache.opacity = DEFAULTS.opacity;
  }
  cache.opacity = Math.max(MIN_OPACITY, Math.min(MAX_OPACITY, cache.opacity));
  writeStorage(cache);
}

export const DICE3D_DEFAULTS = DEFAULTS;
export const DICE3D_HOLD_MIN = MIN_HOLD_SECONDS;
export const DICE3D_HOLD_MAX = MAX_HOLD_SECONDS;
export const DICE3D_OPACITY_MIN = MIN_OPACITY;
export const DICE3D_OPACITY_MAX = MAX_OPACITY;
