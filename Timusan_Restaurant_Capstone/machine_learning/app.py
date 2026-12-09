from flask import Flask, jsonify, request
from predictor import (
    get_job_status,
    predict_all,
    reset_ml_state,
    start_prediction_job,
    stop_prediction_job,
)

app = Flask(__name__)


@app.get("/health")
def health():
    return jsonify({"status": "ok", "service": "Timusan Random Forest API"})


@app.post("/predict-all")
def predict():
    try:
        payload = predict_all()
        return jsonify(payload)
    except FileNotFoundError as exc:
        return jsonify({"error": str(exc)}), 503
    except Exception as exc:
        return jsonify({"error": str(exc)}), 500


@app.post("/predict-all/start")
def predict_start():
    data = request.get_json(silent=True) or {}
    force_retrain = bool(data.get("force_retrain", False))
    state, started = start_prediction_job(force_retrain=force_retrain)
    return jsonify(state), (202 if started else 409)


@app.get("/predict-all/status")
def predict_status():
    return jsonify(get_job_status())


@app.post("/predict-all/stop")
def predict_stop():
    return jsonify(stop_prediction_job())


@app.post("/predict-all/reset")
def predict_reset():
    try:
        payload, code = reset_ml_state()
        return jsonify(payload), code
    except Exception as exc:
        return jsonify({"error": str(exc)}), 500


if __name__ == "__main__":
    app.run(host="127.0.0.1", port=5000, debug=False)
