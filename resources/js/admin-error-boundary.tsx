import ErrorScreen from './error-screen';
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

        return <ErrorScreen code="500"/>;
    }
}
