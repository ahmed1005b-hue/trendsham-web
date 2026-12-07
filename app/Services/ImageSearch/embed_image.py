"""Turn product photos into CLIP image fingerprints (512 numbers) for "search by photo".

One-shot:  python embed_image.py <vision_model.onnx>            (image paths on stdin, one per line)
Worker:    python embed_image.py <vision_model.onnx> --serve <port> [<idle seconds>]

Prints (or answers) one line per image: the L2-normalised float32 vector as base64,
or "ERROR <message>". The worker keeps the model loaded and listens on 127.0.0.1 only:
POST /embed with the paths as the body. It exits after <idle seconds> without requests.
Loads only numpy, Pillow and onnxruntime.
"""

import base64
import sys
import threading
import time
from http.server import BaseHTTPRequestHandler, HTTPServer

import numpy as np
import onnxruntime as ort
from PIL import Image, ImageOps

SIZE = 224
MEAN = np.array([0.48145466, 0.4578275, 0.40821073], dtype=np.float32)
STD = np.array([0.26862954, 0.26130258, 0.27577711], dtype=np.float32)


def prepare(path: str) -> np.ndarray:
    image = ImageOps.exif_transpose(Image.open(path))
    if image.mode in ("RGBA", "LA", "P"):
        # A transparent cut-out is judged on white, like the store's own photos.
        rgba = image.convert("RGBA")
        white = Image.new("RGBA", rgba.size, (255, 255, 255, 255))
        image = Image.alpha_composite(white, rgba)
    image = image.convert("RGB")

    scale = SIZE / min(image.size)
    width, height = max(SIZE, round(image.width * scale)), max(SIZE, round(image.height * scale))
    image = image.resize((width, height), Image.Resampling.BICUBIC)
    left, top = (width - SIZE) // 2, (height - SIZE) // 2
    image = image.crop((left, top, left + SIZE, top + SIZE))

    pixels = (np.asarray(image, dtype=np.float32) / 255.0 - MEAN) / STD
    return pixels.transpose((2, 0, 1))


class Embedder:
    def __init__(self, model_path: str) -> None:
        options = ort.SessionOptions()
        options.log_severity_level = 3
        self.session = ort.InferenceSession(model_path, options, providers=["CPUExecutionProvider"])
        self.input_name = self.session.get_inputs()[0].name
        outputs = [o.name for o in self.session.get_outputs()]
        self.output = "image_embeds" if "image_embeds" in outputs else outputs[0]

    def line(self, path: str) -> str:
        try:
            tensor = np.expand_dims(prepare(path), 0).astype(np.float32)
            vector = self.session.run([self.output], {self.input_name: tensor})[0][0].astype(np.float32)
            vector = vector / max(float(np.linalg.norm(vector)), 1e-6)
            return base64.b64encode(vector.astype("<f4").tobytes()).decode("ascii")
        except Exception as error:  # one bad photo must not stop the others
            return "ERROR " + str(error).replace("\n", " ")[:200]


def serve(embedder: Embedder, port: int, idle_seconds: int) -> None:
    last_used = [time.monotonic()]

    class Handler(BaseHTTPRequestHandler):
        def do_GET(self) -> None:  # health check
            self._reply(200, "ok")

        def do_POST(self) -> None:
            if self.path != "/embed":
                self._reply(404, "not found")
                return
            length = int(self.headers.get("Content-Length") or 0)
            paths = [p.strip() for p in self.rfile.read(length).decode("utf-8").splitlines() if p.strip()]
            last_used[0] = time.monotonic()
            self._reply(200, "\n".join(embedder.line(p) for p in paths))
            last_used[0] = time.monotonic()

        def _reply(self, status: int, body: str) -> None:
            data = body.encode("utf-8")
            self.send_response(status)
            self.send_header("Content-Type", "text/plain; charset=utf-8")
            self.send_header("Content-Length", str(len(data)))
            self.end_headers()
            self.wfile.write(data)

        def log_message(self, *args) -> None:
            pass

    server = HTTPServer(("127.0.0.1", port), Handler)

    def watch_idle() -> None:
        while time.monotonic() - last_used[0] < idle_seconds:
            time.sleep(15)
        server.shutdown()

    threading.Thread(target=watch_idle, daemon=True).start()
    server.serve_forever()


if __name__ == "__main__":
    args = sys.argv[1:]
    if len(args) == 1:
        # Paths come on stdin: a long list would pass the Windows command-line limit.
        embedder = Embedder(args[0])
        for path in [line.strip() for line in sys.stdin.read().splitlines() if line.strip()]:
            print(embedder.line(path), flush=True)
    elif len(args) in (3, 4) and args[1] == "--serve":
        serve(Embedder(args[0]), int(args[2]), int(args[3]) if len(args) == 4 else 1800)
    else:
        sys.exit("usage: embed_image.py <vision_model.onnx> [--serve <port> [<idle seconds>]]")
