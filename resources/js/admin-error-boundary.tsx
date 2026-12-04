import { Component, type ErrorInfo, type ReactNode } from 'react';

type Props = { children: ReactNode; onDismiss?: () => void };

export default class AdminErrorBoundary extends Component<Props, { failed: boolean }> {
    state = { failed: false };

    static getDerivedStateFromError() {
        return { failed: true };
    }

    componentDidCatch(error: Error, info: ErrorInfo) {
        console.error('SEMAR: komponen admin gagal.', error, info.componentStack);
        this.props.onDismiss?.();
    }

    componentDidUpdate(previous: Props) {
        if (this.state.failed && this.props.onDismiss && previous.children !== this.props.children) {
            this.setState({ failed: false });
        }
    }

    render() {
        if (!this.state.failed) return this.props.children;
        if (this.props.onDismiss) return null;

        return <main role="alert" style={{ maxWidth: 560, margin: '15vh auto', padding: 24 }}>
            <h1>Halaman belum dapat ditampilkan</h1>
            <p>Terjadi gangguan tampilan. Muat ulang halaman untuk melanjutkan.</p>
            <button type="button" className="primary" onClick={() => window.location.reload()}>Muat ulang halaman</button>
        </main>;
    }
}
