// 3D ダイス演出の起動エントリポイント
//
// オンセンルーム本体 (js/const.js など非モジュールの古い JS) から使えるように、
// 以下の window グローバル API を公開する:
//
//   window.Dice3D.init(boardSurfaceEl)   : 初期化 (overlay canvas を mount)
//   window.Dice3D.playRoll(spec, totalValue, options)
//                                        : ダイスロール再生
//   window.Dice3D.clearDice()            : ボード上の全ダイス即時消去
//   window.Dice3D.surfaceToDieKey(n)     : 面数から die key を得る
//   window.Dice3D.isSupportedSurface(n)  : 3D 対応面数か
//   window.Dice3D.getSettings()          : 現在の設定取得
//   window.Dice3D.setSettings(patch)     : 設定更新 (localStorage に保存)

import {
  initBoardOverlay,
  playRoll,
  clearDice,
  setBoardSize,
  onRollSettled,
} from './dice3d_board_overlay.js';
import { surfaceToDieKey, isSupportedSurface } from './dice3d_core.js';
import { getSettings, setSettings, DICE3D_DEFAULTS, DICE3D_HOLD_MIN, DICE3D_HOLD_MAX, DICE3D_OPACITY_MIN, DICE3D_OPACITY_MAX } from './dice3d_settings.js';

let initPromise = null;

function init(boardSurfaceEl, options = {}) {
  if (initPromise) return initPromise;
  initPromise = initBoardOverlay(boardSurfaceEl, options).catch((err) => {
    console.warn('[dice3d] init failed', err);
    initPromise = null;
    throw err;
  });
  return initPromise;
}

window.Dice3D = {
  init,
  playRoll,
  clearDice,
  setBoardSize,
  onRollSettled,
  surfaceToDieKey,
  isSupportedSurface,
  getSettings,
  setSettings,
  DEFAULTS: DICE3D_DEFAULTS,
  HOLD_MIN: DICE3D_HOLD_MIN,
  HOLD_MAX: DICE3D_HOLD_MAX,
  OPACITY_MIN: DICE3D_OPACITY_MIN,
  OPACITY_MAX: DICE3D_OPACITY_MAX,
};

// console から簡易テスト可能
// 使い方の例:
//   Dice3D.setSettings({ holdSeconds: 10 })   // 消えるまで 10 秒に
//   Dice3D.setSettings({ opacity: 0.5 })      // 半透明に
//   Dice3D.setSettings({ boardEnabled: false }) // 3D OFF
//   Dice3D.getSettings()                       // 現在の設定確認
console.info('[dice3d] entry loaded, window.Dice3D available. Dice3D.getSettings() / setSettings({...}) で設定変更可能');
