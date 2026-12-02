"""Remove the background of a product photo with the free ISNet model (rembg's isnet-general-use).

Usage: python remove_background.py <model.onnx> <input image> <output.png>

Loads only numpy, Pillow and onnxruntime, so it starts far faster than the rembg CLI.
"""

import sys

import numpy as np
import onnxruntime as ort
from PIL import Image, ImageOps

SIZE = (1024, 1024)


def main(model_path: str, input_path: str, output_path: str) -> None:
    image = ImageOps.exif_transpose(Image.open(input_path)).convert("RGB")

    resized = np.asarray(image.resize(SIZE, Image.Resampling.LANCZOS), dtype=np.float32)
    resized = resized / max(float(resized.max()), 1e-6) - 0.5
    tensor = np.expand_dims(resized.transpose((2, 0, 1)), 0).astype(np.float32)

    options = ort.SessionOptions()
    options.log_severity_level = 3
    session = ort.InferenceSession(model_path, options, providers=["CPUExecutionProvider"])
    prediction = session.run(None, {session.get_inputs()[0].name: tensor})[0][0, 0]

    low, high = float(prediction.min()), float(prediction.max())
    prediction = (prediction - low) / max(high - low, 1e-6)
    mask = Image.fromarray((prediction * 255).astype(np.uint8), mode="L").resize(image.size, Image.Resampling.LANCZOS)

    cutout = image.convert("RGBA")
    cutout.putalpha(mask)
    cutout.save(output_path, "PNG")


if __name__ == "__main__":
    if len(sys.argv) != 4:
        sys.exit("usage: remove_background.py <model.onnx> <input> <output.png>")
    main(sys.argv[1], sys.argv[2], sys.argv[3])
