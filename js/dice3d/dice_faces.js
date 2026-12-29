// Dice face data for the engraved dice set (d2_coin, d4, d6, d8, d10, d12, d20).
//
// Coordinate system: glTF Y-up, GLB root space. That is the orientation
// you get when the .glb is loaded and the loaded scene/group has identity
// rotation, with the die centered at the origin. `normal` is the outward
// face normal, `center` is the face center, both in that space.
//
// resultFaceDirection: which way the result face points when settled.
//   "up"   -> result face normal points +Y (all dice except d4)
//   "down" -> result face normal points -Y (d4 rests on its result face;
//             the opposite vertex points up)
//
// Opposite faces sum to faceCount + 1 (d6=7, d8=9, d10=11, d12=13, d20=21).

export const DICE_FACES = {
  "d2_coin": {
    "resultFaceDirection": "up",
    "faces": [
      {
        "value": 1,
        "normal": [
          0.0,
          1.0,
          -0.0
        ],
        "center": [
          0.0,
          0.045,
          -0.0
        ]
      },
      {
        "value": 2,
        "normal": [
          0.0,
          -1.0,
          -0.0
        ],
        "center": [
          0.0,
          -0.045,
          -0.0
        ]
      }
    ]
  },
  "d4": {
    "resultFaceDirection": "down",
    "faces": [
      {
        "value": 1,
        "normal": [
          -0.666667,
          0.333333,
          0.666667
        ],
        "center": [
          -0.122222,
          0.061111,
          0.122222
        ]
      },
      {
        "value": 2,
        "normal": [
          0.910684,
          0.333333,
          0.244017
        ],
        "center": [
          0.166959,
          0.061111,
          0.044736
        ]
      },
      {
        "value": 3,
        "normal": [
          -0.244017,
          0.333333,
          -0.910684
        ],
        "center": [
          -0.044736,
          0.061111,
          -0.166959
        ]
      },
      {
        "value": 4,
        "normal": [
          -0.0,
          -1.0,
          0.0
        ],
        "center": [
          -0.0,
          -0.183333,
          0.0
        ]
      }
    ]
  },
  "d6": {
    "resultFaceDirection": "up",
    "faces": [
      {
        "value": 1,
        "normal": [
          0.0,
          -1.0,
          -0.0
        ],
        "center": [
          0.0,
          -0.4,
          -0.0
        ]
      },
      {
        "value": 2,
        "normal": [
          0.0,
          0.0,
          -1.0
        ],
        "center": [
          0.0,
          0.0,
          -0.4
        ]
      },
      {
        "value": 3,
        "normal": [
          -1.0,
          0.0,
          -0.0
        ],
        "center": [
          -0.4,
          0.0,
          -0.0
        ]
      },
      {
        "value": 4,
        "normal": [
          1.0,
          0.0,
          -0.0
        ],
        "center": [
          0.4,
          0.0,
          -0.0
        ]
      },
      {
        "value": 5,
        "normal": [
          0.0,
          0.0,
          1.0
        ],
        "center": [
          0.0,
          0.0,
          0.4
        ]
      },
      {
        "value": 6,
        "normal": [
          0.0,
          1.0,
          -0.0
        ],
        "center": [
          0.0,
          0.4,
          -0.0
        ]
      }
    ]
  },
  "d8": {
    "resultFaceDirection": "up",
    "faces": [
      {
        "value": 1,
        "normal": [
          0.0,
          -1.0,
          -0.0
        ],
        "center": [
          0.0,
          -0.317543,
          -0.0
        ]
      },
      {
        "value": 2,
        "normal": [
          0.666667,
          0.333333,
          -0.666667
        ],
        "center": [
          0.211695,
          0.105848,
          -0.211695
        ]
      },
      {
        "value": 3,
        "normal": [
          -0.244017,
          -0.333333,
          -0.910684
        ],
        "center": [
          -0.077486,
          -0.105848,
          -0.289181
        ]
      },
      {
        "value": 4,
        "normal": [
          0.910684,
          -0.333333,
          0.244017
        ],
        "center": [
          0.289181,
          -0.105848,
          0.077486
        ]
      },
      {
        "value": 5,
        "normal": [
          -0.910684,
          0.333333,
          -0.244017
        ],
        "center": [
          -0.289181,
          0.105848,
          -0.077486
        ]
      },
      {
        "value": 6,
        "normal": [
          0.244017,
          0.333333,
          0.910684
        ],
        "center": [
          0.077486,
          0.105848,
          0.289181
        ]
      },
      {
        "value": 7,
        "normal": [
          -0.666667,
          -0.333333,
          0.666667
        ],
        "center": [
          -0.211695,
          -0.105848,
          0.211695
        ]
      },
      {
        "value": 8,
        "normal": [
          -0.0,
          1.0,
          0.0
        ],
        "center": [
          -0.0,
          0.317543,
          0.0
        ]
      }
    ]
  },
  "d10": {
    "resultFaceDirection": "up",
    "faces": [
      {
        "value": 1,
        "normal": [
          0.0,
          -1.0,
          -0.0
        ],
        "center": [
          -0.013371,
          -0.311455,
          0.009701
        ]
      },
      {
        "value": 2,
        "normal": [
          -0.179518,
          -0.556885,
          -0.810958
        ],
        "center": [
          -0.071497,
          -0.167978,
          -0.252881
        ]
      },
      {
        "value": 3,
        "normal": [
          0.978629,
          0.15995,
          -0.129236
        ],
        "center": [
          0.303529,
          0.064143,
          -0.032143
        ]
      },
      {
        "value": 4,
        "normal": [
          0.715776,
          -0.556929,
          0.421301
        ],
        "center": [
          0.218408,
          -0.167996,
          0.146124
        ]
      },
      {
        "value": 5,
        "normal": [
          0.425326,
          0.160007,
          -0.890784
        ],
        "center": [
          0.124357,
          0.064154,
          -0.278741
        ]
      },
      {
        "value": 6,
        "normal": [
          -0.425326,
          -0.160007,
          0.890784
        ],
        "center": [
          -0.124357,
          -0.064154,
          0.278741
        ]
      },
      {
        "value": 7,
        "normal": [
          -0.715776,
          0.556929,
          -0.421301
        ],
        "center": [
          -0.218408,
          0.167996,
          -0.146124
        ]
      },
      {
        "value": 8,
        "normal": [
          -0.978629,
          -0.15995,
          0.129236
        ],
        "center": [
          -0.303529,
          -0.064143,
          0.032143
        ]
      },
      {
        "value": 9,
        "normal": [
          0.179518,
          0.556885,
          0.810958
        ],
        "center": [
          0.071497,
          0.167978,
          0.252881
        ]
      },
      {
        "value": 10,
        "normal": [
          0.0,
          1.0,
          0.0
        ],
        "center": [
          0.013371,
          0.311455,
          -0.009701
        ]
      }
    ]
  },
  "d12": {
    "resultFaceDirection": "up",
    "faces": [
      {
        "value": 1,
        "normal": [
          0.0,
          -1.0,
          -0.0
        ],
        "center": [
          -2.1e-05,
          -0.397327,
          0.0
        ]
      },
      {
        "value": 2,
        "normal": [
          0.89438,
          -0.447307,
          -0.0
        ],
        "center": [
          0.355371,
          -0.177709,
          -0.0
        ]
      },
      {
        "value": 3,
        "normal": [
          0.276346,
          -0.44719,
          0.850678
        ],
        "center": [
          0.109809,
          -0.177696,
          0.337987
        ]
      },
      {
        "value": 4,
        "normal": [
          0.276346,
          -0.44719,
          -0.850678
        ],
        "center": [
          0.109809,
          -0.177696,
          -0.337987
        ]
      },
      {
        "value": 5,
        "normal": [
          -0.723654,
          -0.44719,
          0.525687
        ],
        "center": [
          -0.287518,
          -0.177675,
          0.208887
        ]
      },
      {
        "value": 6,
        "normal": [
          -0.723654,
          -0.44719,
          -0.525687
        ],
        "center": [
          -0.287518,
          -0.177675,
          -0.208887
        ]
      },
      {
        "value": 7,
        "normal": [
          0.723654,
          0.44719,
          0.525687
        ],
        "center": [
          0.287518,
          0.177675,
          0.208887
        ]
      },
      {
        "value": 8,
        "normal": [
          0.723654,
          0.44719,
          -0.525687
        ],
        "center": [
          0.287518,
          0.177675,
          -0.208887
        ]
      },
      {
        "value": 9,
        "normal": [
          -0.276346,
          0.44719,
          0.850678
        ],
        "center": [
          -0.109809,
          0.177696,
          0.337987
        ]
      },
      {
        "value": 10,
        "normal": [
          -0.276346,
          0.44719,
          -0.850678
        ],
        "center": [
          -0.109809,
          0.177696,
          -0.337987
        ]
      },
      {
        "value": 11,
        "normal": [
          -0.89438,
          0.447307,
          -0.0
        ],
        "center": [
          -0.355371,
          0.177709,
          -0.0
        ]
      },
      {
        "value": 12,
        "normal": [
          0.0,
          1.0,
          -0.0
        ],
        "center": [
          2.1e-05,
          0.397327,
          -0.0
        ]
      }
    ]
  },
  "d20": {
    "resultFaceDirection": "up",
    "faces": [
      {
        "value": 1,
        "normal": [
          0.0,
          -1.0,
          -0.0
        ],
        "center": [
          -1.2e-05,
          -0.397327,
          -0.0
        ]
      },
      {
        "value": 2,
        "normal": [
          0.666621,
          -0.745397,
          -0.0
        ],
        "center": [
          0.264876,
          -0.296158,
          -0.0
        ]
      },
      {
        "value": 3,
        "normal": [
          -0.333356,
          -0.745346,
          0.57735
        ],
        "center": [
          -0.132451,
          -0.296146,
          0.229397
        ]
      },
      {
        "value": 4,
        "normal": [
          0.745346,
          -0.333356,
          0.57735
        ],
        "center": [
          0.296146,
          -0.132451,
          0.229397
        ]
      },
      {
        "value": 5,
        "normal": [
          0.745346,
          -0.333356,
          -0.57735
        ],
        "center": [
          0.296146,
          -0.132451,
          -0.229397
        ]
      },
      {
        "value": 6,
        "normal": [
          -0.333356,
          -0.745346,
          -0.57735
        ],
        "center": [
          -0.132451,
          -0.296146,
          -0.229397
        ]
      },
      {
        "value": 7,
        "normal": [
          0.127302,
          -0.333311,
          0.934183
        ],
        "center": [
          0.050584,
          -0.132444,
          0.371172
        ]
      },
      {
        "value": 8,
        "normal": [
          0.127302,
          -0.333311,
          -0.934183
        ],
        "center": [
          0.050584,
          -0.132444,
          -0.371172
        ]
      },
      {
        "value": 9,
        "normal": [
          -0.872698,
          -0.333311,
          0.356794
        ],
        "center": [
          -0.346743,
          -0.132432,
          0.141775
        ]
      },
      {
        "value": 10,
        "normal": [
          -0.872698,
          -0.333311,
          -0.356794
        ],
        "center": [
          -0.346743,
          -0.132432,
          -0.141775
        ]
      },
      {
        "value": 11,
        "normal": [
          0.872698,
          0.333311,
          0.356794
        ],
        "center": [
          0.346743,
          0.132432,
          0.141775
        ]
      },
      {
        "value": 12,
        "normal": [
          0.872698,
          0.333311,
          -0.356794
        ],
        "center": [
          0.346743,
          0.132432,
          -0.141775
        ]
      },
      {
        "value": 13,
        "normal": [
          -0.127302,
          0.333311,
          0.934183
        ],
        "center": [
          -0.050584,
          0.132444,
          0.371172
        ]
      },
      {
        "value": 14,
        "normal": [
          -0.127302,
          0.333311,
          -0.934183
        ],
        "center": [
          -0.050584,
          0.132444,
          -0.371172
        ]
      },
      {
        "value": 15,
        "normal": [
          0.333356,
          0.745346,
          0.57735
        ],
        "center": [
          0.132451,
          0.296146,
          0.229397
        ]
      },
      {
        "value": 16,
        "normal": [
          -0.745346,
          0.333356,
          0.57735
        ],
        "center": [
          -0.296146,
          0.132451,
          0.229397
        ]
      },
      {
        "value": 17,
        "normal": [
          -0.745346,
          0.333356,
          -0.57735
        ],
        "center": [
          -0.296146,
          0.132451,
          -0.229397
        ]
      },
      {
        "value": 18,
        "normal": [
          0.333356,
          0.745346,
          -0.57735
        ],
        "center": [
          0.132451,
          0.296146,
          -0.229397
        ]
      },
      {
        "value": 19,
        "normal": [
          -0.666621,
          0.745397,
          -0.0
        ],
        "center": [
          -0.264876,
          0.296158,
          -0.0
        ]
      },
      {
        "value": 20,
        "normal": [
          -0.0,
          1.0,
          -0.0
        ],
        "center": [
          1.2e-05,
          0.397327,
          -0.0
        ]
      }
    ]
  }
};

export const UP = [0, 1, 0];

export function getFace(die, value) {
  const face = DICE_FACES[die]?.faces.find((f) => f.value === value);
  if (!face) throw new Error(`unknown face: ${die} = ${value}`);
  return face;
}

// Rotate vector v by quaternion q = [x, y, z, w].
export function rotateByQuaternion(v, q) {
  const [x, y, z, w] = q;
  const [vx, vy, vz] = v;
  const cx = y * vz - z * vy + w * vx;
  const cy = z * vx - x * vz + w * vy;
  const cz = x * vy - y * vx + w * vz;
  return [
    vx + 2 * (y * cz - z * cy),
    vy + 2 * (z * cx - x * cz),
    vz + 2 * (x * cy - y * cx),
  ];
}

// Multiply quaternions a * b (apply b first, then a), [x, y, z, w] order.
export function multiplyQuaternions(a, b) {
  const [ax, ay, az, aw] = a;
  const [bx, by, bz, bw] = b;
  return [
    aw * bx + ax * bw + ay * bz - az * by,
    aw * by - ax * bz + ay * bw + az * bx,
    aw * bz + ax * by - ay * bx + az * bw,
    aw * bw - ax * bx - ay * by - az * bz,
  ];
}

// Shortest-arc quaternion rotating unit vector `from` to unit vector `to`.
export function quaternionFromTo(from, to) {
  const dot = from[0] * to[0] + from[1] * to[1] + from[2] * to[2];
  if (dot > 0.999999) return [0, 0, 0, 1];
  if (dot < -0.999999) {
    // opposite vectors: rotate 180 degrees around any perpendicular axis
    const axis = Math.abs(from[0]) < 0.9 ? [1, 0, 0] : [0, 0, 1];
    const cx = from[1] * axis[2] - from[2] * axis[1];
    const cy = from[2] * axis[0] - from[0] * axis[2];
    const cz = from[0] * axis[1] - from[1] * axis[0];
    const len = Math.hypot(cx, cy, cz);
    return [cx / len, cy / len, cz / len, 0];
  }
  const cx = from[1] * to[2] - from[2] * to[1];
  const cy = from[2] * to[0] - from[0] * to[2];
  const cz = from[0] * to[1] - from[1] * to[0];
  const w = 1 + dot;
  const len = Math.hypot(cx, cy, cz, w);
  return [cx / len, cy / len, cz / len, w / len];
}

// Quaternion [x, y, z, w] that settles `die` showing `value` as the result.
// `yaw` (radians, around world +Y) randomizes the facing direction
// without changing the result. Apply to the loaded GLB root/group:
//   group.quaternion.set(...quaternionForResult('d20', 17, Math.random() * Math.PI * 2))
// Note three.js Quaternion.set takes (x, y, z, w), same order as here.
export function quaternionForResult(die, value, yaw = 0) {
  const info = DICE_FACES[die];
  const face = getFace(die, value);
  const target = info.resultFaceDirection === 'down' ? [0, -1, 0] : UP;
  const align = quaternionFromTo(face.normal, target);
  if (!yaw) return align;
  const yawQuat = [0, Math.sin(yaw / 2), 0, Math.cos(yaw / 2)];
  return multiplyQuaternions(yawQuat, align);
}

// Read the result from a settled die's quaternion [x, y, z, w]
// (the rotation applied to the loaded GLB root/group).
export function resultFace(die, quaternion) {
  const info = DICE_FACES[die];
  const down = info.resultFaceDirection === 'down';
  let best = null;
  let bestY = down ? Infinity : -Infinity;
  for (const face of info.faces) {
    const y = rotateByQuaternion(face.normal, quaternion)[1];
    if (down ? y < bestY : y > bestY) {
      bestY = y;
      best = face.value;
    }
  }
  return best;
}
