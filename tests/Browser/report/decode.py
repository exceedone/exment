"""Decode a rendered PDF from the report designer smoke test."""
import io
import subprocess
import sys
from collections import Counter

from PIL import Image
import zxingcpp

image = subprocess.run(
    ["pdftoppm", "-singlefile", "-r", "250", "-png", "-"],
    input=sys.stdin.buffer.read(), capture_output=True, check=True, timeout=30,
).stdout
codes = zxingcpp.read_barcodes(Image.open(io.BytesIO(image)))
expected = [
    "S-001", "A01", "A12345A", "12345670", "4901234567894",
    "123456", "14901234567891", "(01)09506000134352",
    "S-001", "S-001", "S-001",
]
actual = Counter(code.text for code in codes)
if actual != Counter(expected):
    raise SystemExit(f"Unexpected barcode payloads {actual}")
