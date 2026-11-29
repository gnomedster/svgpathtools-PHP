"""Minimal svgwrite stub so the Python oracle can import svgpathtools without
installing svgwrite (only parsing/geometry is used by the oracle)."""


class Drawing:
    def __init__(self, *args, **kwargs):
        self.args = args
        self.kwargs = kwargs

    def add(self, *args, **kwargs):
        return None

    def saveas(self, *args, **kwargs):
        return None


class _Text:
    def __call__(self, *args, **kwargs):
        return None


text = _Text()
