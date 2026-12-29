// 3D ダイス演出のコアロジック (three.js + cannon-es + preset 再生)
//
// PoC v9 (tools/dice3d_poc/main_v9_preset.js) から本番用に抽出。
// 副作用を減らし、board overlay / window result 両方から使えるよう関数化。

import * as THREE from 'three';
import { GLTFLoader } from 'three/addons/loaders/GLTFLoader.js';
import { ConvexHull } from 'three/addons/math/ConvexHull.js';
import * as CANNON from 'cannon-es';
import { DICE_FACES, resultFace } from './dice_faces.js';

const DEFAULT_PRESETS_URL = './js/dice3d/dice_presets.json';
const DEFAULT_GLB_BASE = './assets/dice3d/';

// プリセット読み込み済みフラグとデータ
let PRESET_DATA = null;
// GLB + ConvexPolyhedron キャッシュ: die -> { template: THREE.Group, shape: CANNON.ConvexPolyhedron }
const glbCache = new Map();
const gltfLoader = new GLTFLoader();

// preset_generator と一致するパラメータ (JSON から読み出して上書きされる)
let physParams = {
  wallHalfSize: 2.0,
  dieSize: 0.6,
  gravity: -25,
  restitution: 0.35,
  friction: 0.4,
};

export const DICE_FACE_COUNT = Object.freeze({
  d2_coin: 2, d4: 4, d6: 6, d8: 8, d10: 10, d12: 12, d20: 20,
});

export const SUPPORTED_SURFACES = Object.freeze([2, 4, 6, 8, 10, 12, 20]);

// WebGL サポート検出 (非対応ブラウザは overlay 作成をスキップし 2D 画像のみ使う)
let _webglSupported = null;
export function isWebGLSupported() {
  if (_webglSupported !== null) return _webglSupported;
  try {
    const canvas = document.createElement('canvas');
    const gl = canvas.getContext('webgl2')
            || canvas.getContext('webgl')
            || canvas.getContext('experimental-webgl');
    _webglSupported = !!gl;
  } catch (e) {
    _webglSupported = false;
  }
  return _webglSupported;
}

export function surfaceToDieKey(surface) {
  return surface === 2 ? 'd2_coin' : `d${surface}`;
}

export function isSupportedSurface(surface) {
  return SUPPORTED_SURFACES.includes(surface);
}

// -------------------------------------------------------- preset ロード (1 回のみ)
export async function loadPresets(url = DEFAULT_PRESETS_URL) {
  if (PRESET_DATA) return PRESET_DATA;
  const res = await fetch(url);
  if (!res.ok) throw new Error(`preset load failed: ${res.status}`);
  PRESET_DATA = await res.json();
  physParams = {
    wallHalfSize: PRESET_DATA.wallHalfSize ?? physParams.wallHalfSize,
    dieSize: PRESET_DATA.dieSize ?? physParams.dieSize,
    gravity: PRESET_DATA.gravity ?? physParams.gravity,
    restitution: PRESET_DATA.restitution ?? physParams.restitution,
    friction: PRESET_DATA.friction ?? physParams.friction,
  };
  return PRESET_DATA;
}

export function getPhysParams() {
  return { ...physParams };
}

export function pickPreset(die, value) {
  if (!PRESET_DATA) return null;
  const faces = PRESET_DATA.presets[die];
  if (!faces) return null;
  const arr = faces[String(value)];
  if (!arr || arr.length === 0) return null;
  return arr[Math.floor(Math.random() * arr.length)];
}

// -------------------------------------------------------- GLB + ConvexPolyhedron ロード
export async function loadDie(die, glbBase = DEFAULT_GLB_BASE) {
  if (glbCache.has(die)) return glbCache.get(die);
  const url = glbBase + die + '.glb';
  const gltf = await new Promise((resolve, reject) => gltfLoader.load(url, resolve, undefined, reject));

  // GLB 頂点から ConvexPolyhedron を構築
  const vertices = [];
  gltf.scene.updateMatrixWorld(true);
  gltf.scene.traverse((obj) => {
    if (!obj.isMesh) return;
    const pos = obj.geometry.attributes.position;
    const mat = obj.matrixWorld;
    const v = new THREE.Vector3();
    for (let i = 0; i < pos.count; i++) {
      v.fromBufferAttribute(pos, i).applyMatrix4(mat);
      vertices.push(v.clone());
    }
  });
  const scaled = vertices.map(v => v.clone().multiplyScalar(physParams.dieSize));
  const hull = new ConvexHull().setFromPoints(scaled);

  const cannonVertices = [];
  const vertexMap = new Map();
  const cannonFaces = [];
  for (const face of hull.faces) {
    const indices = [];
    let edge = face.edge;
    const start = edge;
    do {
      const p = edge.head().point;
      const key = `${p.x.toFixed(6)},${p.y.toFixed(6)},${p.z.toFixed(6)}`;
      let idx = vertexMap.get(key);
      if (idx === undefined) {
        idx = cannonVertices.length;
        cannonVertices.push(new CANNON.Vec3(p.x, p.y, p.z));
        vertexMap.set(key, idx);
      }
      indices.push(idx);
      edge = edge.next;
    } while (edge !== start);
    cannonFaces.push(indices);
  }
  const shape = new CANNON.ConvexPolyhedron({ vertices: cannonVertices, faces: cannonFaces });

  const entry = { template: gltf.scene, shape };
  glbCache.set(die, entry);
  return entry;
}

// -------------------------------------------------------- 独立物理ワールド
export function createWorld() {
  const w = new CANNON.World();
  w.gravity.set(0, physParams.gravity, 0);
  w.broadphase = new CANNON.NaiveBroadphase();

  const diceMat = new CANNON.Material('dice');
  const floorMat = new CANNON.Material('floor');
  w.addContactMaterial(new CANNON.ContactMaterial(diceMat, floorMat, {
    friction: physParams.friction, restitution: physParams.restitution,
  }));

  const floorBody = new CANNON.Body({ mass: 0, material: floorMat });
  floorBody.addShape(new CANNON.Plane());
  floorBody.quaternion.setFromEuler(-Math.PI / 2, 0, 0);
  w.addBody(floorBody);

  const makeWall = (rx, ry, px, pz) => {
    const b = new CANNON.Body({ mass: 0, material: floorMat });
    b.addShape(new CANNON.Plane());
    b.quaternion.setFromEuler(rx, ry, 0);
    b.position.set(px, 0, pz);
    w.addBody(b);
  };
  const half = physParams.wallHalfSize;
  makeWall(0, Math.PI / 2, -half, 0);
  makeWall(0, -Math.PI / 2, half, 0);
  makeWall(0, 0, 0, -half);
  makeWall(0, Math.PI, 0, half);

  return { world: w, diceMat };
}

// -------------------------------------------------------- ダイス投入ヘルパー
// ctx: createWorld() の戻り、shape: ConvexPolyhedron、preset: pickPreset() の戻り
// 戻り: cannon body
export function spawnDie(ctx, shape, preset) {
  const body = new CANNON.Body({ mass: 1, material: ctx.diceMat });
  body.addShape(shape);
  body.position.set(...preset.position);
  body.quaternion.set(...preset.quaternion);
  body.velocity.set(...preset.velocity);
  body.angularVelocity.set(...preset.angularVelocity);
  ctx.world.addBody(body);
  return body;
}

// -------------------------------------------------------- 停止判定
export const SETTLE_LIN = 0.15;
export const SETTLE_ANG = 0.3;
export const SETTLE_SUSTAIN_MS = 150;
export const MIN_ROLL_MS = 400;
export const MAX_ROLL_MS = 5000;

export function isSettled(body) {
  return body.velocity.length() < SETTLE_LIN &&
         body.angularVelocity.length() < SETTLE_ANG;
}

// -------------------------------------------------------- 結果検証 (読み戻し)
export function verifyResult(die, body) {
  const q = [body.quaternion.x, body.quaternion.y, body.quaternion.z, body.quaternion.w];
  return resultFace(die, q);
}

export { THREE, CANNON };
