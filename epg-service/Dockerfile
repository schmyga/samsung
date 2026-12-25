FROM python:3.12-slim
WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY app ./app
ENV EPG_DATA=/data EPG_REFRESH_HOURS=4 EPG_MAX_DOWNLOAD_MB=512
VOLUME ["/data"]
EXPOSE 8787
CMD ["uvicorn", "app.main:app", "--host", "0.0.0.0", "--port", "8787", "--workers", "1"]
